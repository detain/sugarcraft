<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tui;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\McpLaunchEnabledTrait;
use SugarCraft\Code\Tui\McpPanel;

/**
 * E689: the `/mcp` panel renders the LIVE inventory, nothing else.
 *
 * The E191 contract, applied: every row this suite asserts comes from calling
 * the SAME {@see Bootstrap::mcpServerInventory()} the panel consumes in
 * production, over a fixture `.mcp.json` whose server names are RANDOM per
 * run. A panel that hard-coded a roster would fail the headline row on its
 * first randomised name; a discovery path that drifted from the CLI's would
 * fail the row-count equality, because both readers go through
 * `mcpConfigDecision()`.
 *
 * The trust gate is exercised with the real grant file (a HOME sandbox plus
 * `<home>/.candy-code/config.json` naming the fixture root under
 * `trustedProjectMcp`) rather than mocked, so "the panel tells an untrusted
 * operator the truth" is a fact about the shipped gate, not about a stub.
 */
final class McpPanelTest extends TestCase
{
    use HomeSandboxTrait;
    use McpLaunchEnabledTrait;

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armMcpLaunchEnabled();

        $this->tmpDir = sys_get_temp_dir() . '/sc_mcp_panel_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o755, true);
    }

    protected function tearDown(): void
    {
        $this->removeTree($this->tmpDir);
        $this->restoreHomeSandbox();
        $this->restoreMcpLaunchEnabled();

        parent::tearDown();
    }

    /**
     * ABSENT project: the panel says so plainly and invents no server rows.
     */
    public function testAbsentProjectRendersNoneWithoutInventingRows(): void
    {
        $root = $this->makeRoot();
        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_ABSENT, $inventory['status']);

        $out = McpPanel::render($inventory);

        self::assertStringContainsString('MCP Project Config', $out);
        self::assertStringContainsString('no .mcp.json', $out);
        self::assertStringNotContainsString('   - ', $out, 'an absent project has no servers to list');
    }

    /**
     * E709: the cold panel TEACHES. Both guidance lines print on the absent
     * state — naming where servers come from, the zero-auth http truth, and
     * the docs section — and neither line may impersonate a server row.
     */
    public function testAbsentProjectGetsTheDiscoveryGuidance(): void
    {
        $root = $this->makeRoot();
        $out = McpPanel::render(Bootstrap::mcpServerInventory($root));

        self::assertStringContainsString(McpPanel::guidanceAdd(), $out);
        self::assertStringContainsString('mcpServers', $out, 'the hint must name the actual key');
        self::assertStringContainsString(McpPanel::guidanceRecipe(), $out);
        self::assertStringContainsString(McpPanel::GUIDANCE_SECTION, $out, 'the panel must point at the docs section by name');
        self::assertStringNotContainsString('   - ', $out, 'guidance lines are two-space rows, never server rows');
    }

    /**
     * E709 guidance polarity: a trusted root that declares NOTHING still gets
     * the hint (that frame also reads as "setup required"); a root that
     * DECLARES servers does not (there is nothing to teach yet); and a
     * refused root does not either (its next action is the trust opt-in the
     * status line already names, not a recipe).
     */
    public function testGuidancePrintsOnEmptyStatesAndStandsDownOtherwise(): void
    {
        $empty = $this->makeRoot();
        file_put_contents($empty . '/' . Bootstrap::MCP_CONFIG_FILENAME, '{"mcpServers":{}}');
        $this->trustRoot($empty);

        $cold = McpPanel::render(Bootstrap::mcpServerInventory($empty));
        self::assertStringContainsString('Servers: none declared.', $cold);
        self::assertStringContainsString(McpPanel::guidanceAdd(), $cold, 'a trusted-but-empty file is still a cold surface');

        $named = 'kestrel-' . bin2hex(random_bytes(4));
        file_put_contents($empty . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$named => ['type' => 'http', 'url' => 'https://example.invalid/' . $named]],
        ], JSON_THROW_ON_ERROR));
        $warm = McpPanel::render(Bootstrap::mcpServerInventory($empty), 140);
        self::assertStringContainsString($named, $warm);
        self::assertStringNotContainsString(McpPanel::guidanceAdd(), $warm, 'a server list stands the hint down');

        $refused = $this->makeRoot();
        file_put_contents($refused . '/' . Bootstrap::MCP_CONFIG_FILENAME, '{"mcpServers":{}}');
        $out = McpPanel::render(Bootstrap::mcpServerInventory($refused));
        self::assertStringNotContainsString(McpPanel::guidanceAdd(), $out, 'a refusal state teaches the opt-in, not the recipe');
    }

    /**
     * THE HEADLINE (E191): for a TRUSTED root, the panel's rows are exactly
     * the live inventory's rows — every randomised name, every type as
     * written, every detail — no more, no less.
     */
    public function testTrustedPanelRowsAreExactlyTheLiveInventoryRows(): void
    {
        $root = $this->makeRoot();
        $stdio = 'zephyr-' . bin2hex(random_bytes(4));
        $http = 'quill-' . bin2hex(random_bytes(4));
        $git = 'onyx-' . bin2hex(random_bytes(4));
        $weird = 'wren-' . bin2hex(random_bytes(4));

        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                $stdio => ['command' => '/usr/bin/' . $stdio . '-runner', 'args' => ['--quiet', 'serve']],
                $http => ['type' => 'http', 'url' => 'https://example.invalid/' . $http],
                $git => ['type' => 'git', 'path' => 'tools/' . $git],
                $weird => ['type' => 'sarcophagus', 'command' => 'nope'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_TRUSTED, $inventory['status'], 'fixture must reach the trusted tier');
        self::assertCount(4, $inventory['servers']);

        $out = McpPanel::render($inventory, 140);

        self::assertStringContainsString('trusted', $out);
        self::assertStringContainsString('Servers (4):', $out);
        foreach ($inventory['servers'] as $server) {
            self::assertStringContainsString(
                $server['name'],
                $out,
                'the panel dropped a server the live inventory returned',
            );
            self::assertStringContainsString('[' . $server['type'] . ']', $out);
            if ($server['detail'] !== '') {
                self::assertStringContainsString($server['detail'], $out);
            }
        }
        // Unknown types pass through as written — the string IS the diagnosis.
        self::assertStringContainsString('[sarcophagus]', $out);
        self::assertSame(4, substr_count($out, "\n   - "), 'row count must equal the inventory count');
    }

    /**
     * UNTRUSTED root: the panel reports present-but-untrusted and does NOT
     * leak the names the file declares — the same refusal the launch applies,
     * because both read one decision path.
     */
    public function testUntrustedRootHidesTheRosterTheFileDeclares(): void
    {
        $root = $this->makeRoot();
        $secret = 'falcon-' . bin2hex(random_bytes(4));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$secret => ['command' => 'everthing']],
        ], JSON_THROW_ON_ERROR));

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_UNTRUSTED, $inventory['status']);

        $out = McpPanel::render($inventory);

        self::assertStringContainsString('NOT TRUSTED', $out);
        self::assertStringContainsString('not listed', $out);
        self::assertStringNotContainsString($secret, $out, 'the panel must not enumerate what the gate refuses to run');
    }

    /**
     * A declared-but-undecodable config surfaces the inventory's own error
     * sentence — the panel adds no diagnosis of its own.
     */
    public function testMalformedConfigSurfacesTheInventoryErrorSentence(): void
    {
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, '{not json at all');
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_TRUSTED, $inventory['status']);
        self::assertIsString($inventory['error']);

        $out = McpPanel::render($inventory);

        self::assertStringContainsString($inventory['error'], $out);
        self::assertStringContainsString('not valid JSON', $out);
    }

    /**
     * The clip is DISPLAY-WIDTH safe (review item 2): a CJK+emoji payload
     * whose byte length vastly exceeds the pane is forced through the
     * width-60 clip. The old `substr()` byte-cut would split a codepoint
     * (invalid UTF-8 out), and a naive `mb_substr()` would overrun the cell
     * grid by the number of wide glyphs. Three invariants: valid encoding
     * throughout, every row inside the pane, and the ellipsis demonstrably
     * fired — a clip that silently never ran would pass the first two.
     */
    public function testWideUtf8RowsClipByDisplayWidthWithoutSplittingCodepoints(): void
    {
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                '対話サーバー-' . bin2hex(random_bytes(3)) => [
                    'command' => '/srv/言語サーバー/' . str_repeat('あいう', 30) . '/bin/run 🧪🧪🧪',
                ],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_TRUSTED, $inventory['status']);

        $width = 60;
        $out = McpPanel::render($inventory, $width);

        self::assertTrue(
            mb_check_encoding($out, 'UTF-8'),
            'the row clip split a codepoint — clipping must go through Width, not substr',
        );
        $clipped = 0;
        foreach (explode("\n", $out) as $row) {
            self::assertLessThanOrEqual(
                $width,
                \SugarCraft\Core\Util\Width::string($row),
                'a row overflows the pane in DISPLAY cells: ' . $row,
            );
            if (str_contains($row, '…')) {
                $clipped++;
            }
        }
        self::assertGreaterThan(
            0,
            $clipped,
            'the CJK payload demands a clip at width 60; no ellipsis anywhere means the clip never ran',
        );
    }

    // -------------------------------------------------------------------------
    // E698: the liveness block
    // -------------------------------------------------------------------------

    /**
     * THE BYTE-STABILITY LAW: every existing pin in this file renders the
     * cold process. An EMPTY liveness map must be byte-identical to no map at
     * all — m2 mutates this by adding a single blank row, and this test is
     * what reddens.
     */
    public function testAnEmptyLivenessMapRendersByteIdenticalToTheColdPanel(): void
    {
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                'sable-' . bin2hex(random_bytes(3)) => ['command' => '/usr/bin/thing'],
                'boreal-' . bin2hex(random_bytes(3)) => ['type' => 'http', 'url' => 'https://example.invalid/x'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_TRUSTED, $inventory['status']);

        self::assertSame(
            McpPanel::render($inventory, 100),
            McpPanel::render($inventory, 100, []),
            'a cold process (empty started-map) must not gain a single byte',
        );

        // The equality above alone cannot catch a gate that fires on the
        // EMPTY map too (it would mutate both renders alike) — so pin the
        // cold shape against what the pre-E698 panel never said: no
        // summary, no suffix, no changed-line anywhere.
        $cold = McpPanel::render($inventory, 100, []);
        self::assertStringNotContainsString('  Live in this process:', $cold);
        self::assertStringNotContainsString(' · ', $cold);
        self::assertStringNotContainsString('changed since launch', $cold);
    }

    /**
     * The suffix vocabulary on the rows plus the summary line — up, exited,
     * ready, ready (in-process), and ` · not up` for the declared-but-absent
     * row that gives {@see \SugarCraft\Code\MCP\McpClient::startServer()}'s
     * silent skip a voice. Counts are derived here the same way the panel
     * derives them (intersection of map keys and declared names).
     */
    public function testLivenessSuffixesAndSummaryRideTheDeclaredRows(): void
    {
        $root = $this->makeRoot();
        $up = 'aurel-' . bin2hex(random_bytes(3));
        $ready = 'brume-' . bin2hex(random_bytes(3));
        $dead = 'cern-' . bin2hex(random_bytes(3));
        $missing = 'dune-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                $up => ['command' => '/usr/bin/' . $up],
                $ready => ['type' => 'http', 'url' => 'https://example.invalid/' . $ready],
                $dead => ['type' => 'git'],
                $missing => ['command' => '/usr/bin/' . $missing],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $liveness = [
            $up => ['transport' => 'stdio', 'up' => true, 'tools' => 5],
            $ready => ['transport' => 'http', 'up' => true, 'tools' => 12],
            $dead => ['transport' => 'git', 'up' => false, 'tools' => 3],
        ];

        $out = McpPanel::render($inventory, 160, $liveness);

        self::assertStringContainsString($up . ' [stdio] /usr/bin/' . $up . ' · up 5 tools', $out);
        self::assertStringContainsString(' · ready 12 tools', $out);
        self::assertStringContainsString(' · exited 3 tools', $out);
        self::assertStringContainsString($missing . ' [stdio] /usr/bin/' . $missing . ' · not up', $out);
        self::assertStringNotContainsString($missing . ' [stdio] /usr/bin/' . $missing . "\n", $out,
            'the not-up row must carry its suffix — an unsuffixed row would render the silent skip invisible again');
        self::assertStringContainsString(
            "  Live in this process: 3 of 4 declared (other sessions' servers are not visible here)",
            $out,
        );
        self::assertSame(4, substr_count($out, "\n   - "), 'liveness must never change the declared row count');
    }

    /**
     * MCP-1: a row whose server answered the launch-time surface pass carries
     * ` · N resources` after the tool count; a row without the key must read
     * exactly as before it — never asked and zero-resources are different
     * facts and only one of them may print.
     */
    public function testTheSurfacePassCountJoinsTheSuffixOnlyWhenTheSnapshotCarriesIt(): void
    {
        $root = $this->makeRoot();
        $counted = 'vesper-' . bin2hex(random_bytes(3));
        $plain = 'umber-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                $counted => ['command' => '/usr/bin/' . $counted],
                $plain => ['command' => '/usr/bin/' . $plain],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $out = McpPanel::render(Bootstrap::mcpServerInventory($root), 160, [
            $counted => ['transport' => 'stdio', 'up' => true, 'tools' => 5, 'resources' => 7],
            $plain => ['transport' => 'stdio', 'up' => true, 'tools' => 3],
        ]);

        self::assertStringContainsString($counted . ' [stdio] /usr/bin/' . $counted . ' · up 5 tools · 7 resources', $out);
        self::assertStringContainsString($plain . ' [stdio] /usr/bin/' . $plain . ' · up 3 tools' . "\n", $out);
        self::assertStringNotContainsString('0 resources', $out);
    }

    /**
     * The git label is deliberately longer than the http one — "(in-process)"
     * is the distinction the operator needs when two rows both say ready.
     */
    public function testGitTransportReadsReadyInProcess(): void
    {
        $root = $this->makeRoot();
        $name = 'gitside-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['type' => 'git']],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $name => ['transport' => 'git', 'up' => true, 'tools' => 42],
        ]);

        self::assertStringContainsString(' · ready (in-process) 42 tools', $out);
    }

    /**
     * E699 §7.6 — the fourth transport renders through the EXISTING suffix
     * vocabulary (`up`, the stdio word: a spawned child that is running is
     * running), and the row's detail half is the fixed label, never the
     * operator's binary path. A panel row that echoed the path would put a
     * machine-local secret-adjacent string into every transcript frame the
     * pane reaches.
     */
    public function testClaudeMcpTransportReadsUpAndItsRowCarriesNoOperatorPath(): void
    {
        $root = $this->makeRoot();
        $name = 'operatorside-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['type' => 'claude-mcp']],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $name => ['transport' => 'claude-mcp', 'up' => true, 'tools' => 7],
        ]);

        self::assertStringContainsString(
            $name . ' [claude-mcp] (operator-supplied) · up 7 tools',
            $out,
            'the configured claude-mcp row must ride the existing suffix vocabulary',
        );
        self::assertStringNotContainsString('/usr/bin/', $out, 'the panel must not echo binary paths for this transport');
    }

    /**
     * The mirror gap: this process started a server the CURRENT inventory no
     * longer declares — config edited or deleted after the launch that froze
     * it. Its tools stay attributable.
     */
    public function testStartedButNoLongerDeclaredGetsItsOwnRow(): void
    {
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => ['kept-' . bin2hex(random_bytes(3)) => ['command' => '/bin/ok']],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $orphan = 'drifted-' . bin2hex(random_bytes(3));
        $out = McpPanel::render($inventory, 160, [
            (string) ($inventory['servers'][0]['name']) => ['transport' => 'stdio', 'up' => true, 'tools' => 1],
            $orphan => ['transport' => 'stdio', 'up' => true, 'tools' => 9],
        ]);

        self::assertStringContainsString('  Started but no longer declared: ' . $orphan . ' (9 tools)', $out);
        self::assertStringNotContainsString('Started but no longer declared: ' . $inventory['servers'][0]['name'], $out,
            'a declared-and-started server must not ALSO get the orphan line — suppression of declared rows is the claim');
        self::assertStringContainsString('  Live in this process: 1 of 1 declared', $out,
            'the summary counts DECLARED rows only — the orphan lives in its own section');
    }

    /**
     * THE LEAK GATE HOLDS UNDER LIVENESS: untrusted status suppresses the
     * entire block even when a non-empty map arrives — a caller cannot talk
     * the panel into printing, through "what this process started", the same
     * roster the discovery gate withholds. This is the m3 mutation target.
     */
    public function testUntrustedStatusSuppressesTheWholeLivenessBlock(): void
    {
        $root = $this->makeRoot();
        $secret = 'wraith-' . bin2hex(random_bytes(4));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$secret => ['command' => 'everthing']],
        ], JSON_THROW_ON_ERROR));
        // Deliberate: NO trustRoot().

        $inventory = Bootstrap::mcpServerInventory($root);
        self::assertSame(Bootstrap::MCP_UNTRUSTED, $inventory['status']);

        $out = McpPanel::render($inventory, 120, [
            $secret => ['transport' => 'stdio', 'up' => true, 'tools' => 4],
        ]);

        self::assertStringNotContainsString($secret, $out);
        self::assertStringNotContainsString('Live in this process', $out);
        self::assertStringNotContainsString(' · ', $out);
    }

    /**
     * The unknown-transport fallback: `up: null` must read as unknown, not as
     * a defaulted dead-or-alive claim.
     */
    public function testUnknownTransportReadsStateUnknown(): void
    {
        $root = $this->makeRoot();
        $name = 'strange-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['type' => 'sarcophagus']],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $name => ['transport' => 'other', 'up' => null, 'tools' => 0],
        ]);

        self::assertStringContainsString(' · state unknown', $out);
        self::assertStringNotContainsString(' · exited', $out);
    }

    /**
     * C-MCP-4.b: the session-disable overlay REPLACES the transport suffix.
     * The row carries `up: true` and its cached tool count — the process is
     * alive and the roster stands — but the panel tells the story the human
     * needs: this session is refusing its calls, by command.
     */
    public function testASessionDisabledServerRendersTheDisabledOverlay(): void
    {
        $name = 'rtdis-' . bin2hex(random_bytes(3));
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['type' => 'stdio', 'command' => '/usr/bin/' . $name]],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $name => ['transport' => 'stdio', 'up' => true, 'tools' => 3, 'disabled' => true],
        ]);

        self::assertStringContainsString($name . ' [stdio] /usr/bin/' . $name . ' · disabled', $out);
        self::assertStringNotContainsString(' · up', $out, 'the overlay replaces the transport suffix, it does not stack behind it');
    }

    /** Absent or false `disabled` must render exactly as before the overlay existed. */
    public function testTheDisabledFlagDoesNotDisturbRowsThatDoNotCarryIt(): void
    {
        $name = 'rtok-' . bin2hex(random_bytes(3));
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['type' => 'stdio', 'command' => '/usr/bin/' . $name]],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $name => ['transport' => 'stdio', 'up' => true, 'tools' => 3, 'disabled' => false],
        ]);

        self::assertStringContainsString($name . ' [stdio] /usr/bin/' . $name . ' · up', $out);
        self::assertStringNotContainsString(' · disabled', $out);
    }

    /**
     * ISS-042: an http entry refused 401/403 keeps its declared row with an
     * `auth-required HTTP 401` marker — neither `not up` (a mystery) nor
     * `exited` (it never had a process). The row arrives from
     * {@see McpClient::startedSnapshot()}'s post-ISS-042 auth pass.
     */
    public function testAnAuthRefusingServerRendersItsOwnMarker(): void
    {
        $name = 'authref-' . bin2hex(random_bytes(3));
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['type' => 'http', 'url' => 'http://mock.invalid/rpc']],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $name => ['transport' => 'http', 'up' => false, 'tools' => 0, 'auth-required' => 401],
        ]);

        self::assertStringContainsString($name . ' [http] http://mock.invalid/rpc · auth-required HTTP 401', $out);
        self::assertStringNotContainsString($name . ' [http] http://mock.invalid/rpc · not up', $out);
        self::assertStringNotContainsString(' · exited', $out);
    }

    /**
     * MCP-4: a live legacy-SSE session reads EXACTLY like the streamable-http
     * one — same `ready` word, its own `[sse]` tag from the declared type —
     * and a credential refusal on the same transport keeps the ISS-042
     * marker rather than falling to `exited` (no process ever died).
     *
     * Rows are asserted per LINE without pinning the detail cell: the
     * inventory's `detail` match (Bootstrap.php, serialization-forbidden to
     * this lane) has no `sse` leg yet, so the URL is absent TODAY; the weld
     * one-liner adds it and these assertions must ride both worlds.
     */
    public function testTheSseTransportSharesTheReadyVocabularyAndTheAuthMarker(): void
    {
        $live = 'sseen-' . bin2hex(random_bytes(3));
        $refused = 'sseauth-' . bin2hex(random_bytes(3));
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                $live => ['type' => 'sse', 'url' => 'http://legacy.invalid/sse'],
                $refused => ['type' => 'sse', 'url' => 'http://mock.invalid/legacy'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            $live => ['transport' => 'sse', 'up' => true, 'tools' => 7],
            $refused => ['transport' => 'sse', 'up' => false, 'tools' => 0, 'auth-required' => 401],
        ]);

        $lines = explode("\n", $out);
        $liveLine = self::lineNaming($lines, $live);
        $refusedLine = self::lineNaming($lines, $refused);

        self::assertStringContainsString($live . ' [sse]', $liveLine);
        self::assertStringContainsString(' · ready 7 tools', $liveLine);
        self::assertStringContainsString($refused . ' [sse]', $refusedLine);
        self::assertStringContainsString(' · auth-required HTTP 401', $refusedLine);
        self::assertStringNotContainsString(' · exited', $out,
            'a transport with no process must never borrow the exited word');
    }

    /**
     * @param list<string> $lines
     */
    private static function lineNaming(array $lines, string $needle): string
    {
        foreach ($lines as $line) {
            if (str_contains($line, $needle)) {
                return $line;
            }
        }

        self::fail("no rendered row names {$needle}");
    }

    /**
     * A suffixed CJK row at width 60: the clip must still hold the pane in
     * DISPLAY cells and must keep the suffix end intact (middle-truncate
     * preserves both ends — the tools word is proof the tail survived).
     */
    public function testWideCjkRowWithLivenessSuffixStillClipsToThePane(): void
    {
        $root = $this->makeRoot();
        $name = '応答サーバー-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [
                $name => ['command' => '/srv/' . str_repeat('語', 40) . '/bin/run'],
            ],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 60, [
            $name => ['transport' => 'stdio', 'up' => true, 'tools' => 7],
        ]);

        self::assertTrue(mb_check_encoding($out, 'UTF-8'));
        $rows = explode("\n", $out);
        $sawSuffixTail = false;
        foreach ($rows as $row) {
            self::assertLessThanOrEqual(60, \SugarCraft\Core\Util\Width::string($row), 'row overflow: ' . $row);
            if (str_contains($row, ' · up 7 tools')) {
                $sawSuffixTail = true;
            }
        }
        self::assertTrue($sawSuffixTail, 'the suffix tail must survive a middle clip — the whole point of the placement');
        self::assertStringContainsString('…', $out, 'the clip demonstrably fired on this payload');
    }

    /**
     * E703-α polarity: the changed-since-launch row appears ONLY on true.
     * False (digest matches) and null (no digest — cold process, unreadable
     * at store time) both answer nothing: the panel states facts it holds,
     * never defaults.
     */
    public function testTheConfigChangedLineAppearsOnlyOnTrue(): void
    {
        $root = $this->makeRoot();
        $name = 'drift-' . bin2hex(random_bytes(3));
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => [$name => ['command' => '/bin/thing']],
        ], JSON_THROW_ON_ERROR));
        $this->trustRoot($root);

        $inventory = Bootstrap::mcpServerInventory($root);
        $liveness = [$name => ['transport' => 'stdio', 'up' => true, 'tools' => 2]];
        $needle = 'Config: changed since launch';

        self::assertStringContainsString(
            $needle . ' — restart CandyCode to apply (reload is not implemented)',
            McpPanel::render($inventory, 160, $liveness, true),
        );
        self::assertStringNotContainsString($needle, McpPanel::render($inventory, 160, $liveness, false));
        self::assertStringNotContainsString($needle, McpPanel::render($inventory, 160, $liveness));
        self::assertSame(
            McpPanel::render($inventory, 160, $liveness),
            McpPanel::render($inventory, 160, $liveness, null),
            'the fourth argument must default to exactly the three-argument render',
        );
    }

    /**
     * The changed line is part of the liveness block, so the trust gate holds
     * over it too: a planted true on an untrusted root renders nothing — the
     * sentence names the file's state, and on this tier the panel has
     * withheld even the roster.
     */
    public function testUntrustedRootSuppressesTheConfigChangedLineToo(): void
    {
        $root = $this->makeRoot();
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => ['hidden-' . bin2hex(random_bytes(3)) => ['command' => '/bin/thing']],
        ], JSON_THROW_ON_ERROR));
        // Deliberate: NO trustRoot().

        $inventory = Bootstrap::mcpServerInventory($root);
        $out = McpPanel::render($inventory, 160, [
            'x' => ['transport' => 'stdio', 'up' => true, 'tools' => 1],
        ], true);

        self::assertStringNotContainsString('Config: changed since launch', $out);
        self::assertStringNotContainsString('reload is not implemented', $out);
    }

    // -------------------------------------------------------------------------
    // Fixture plumbing
    // -------------------------------------------------------------------------

    private function makeRoot(): string
    {
        $root = $this->tmpDir . '/proj-' . bin2hex(random_bytes(4));
        mkdir($root, 0o755, true);

        return $root;
    }

    /**
     * Grant MCP trust for $root the shipped way: the operator's
     * `<home>/.candy-code/config.json` under `trustedProjectMcp`.
     */
    private function trustRoot(string $root): void
    {
        $home = $this->tmpDir . '/home-' . bin2hex(random_bytes(4));
        $this->useHomeSandbox($home);

        $canonical = realpath($root);
        self::assertIsString($canonical);

        mkdir($home . '/.candy-code', 0o700, true);
        file_put_contents($home . '/.candy-code/config.json', json_encode([
            'trustedProjectMcp' => [$canonical],
        ], JSON_THROW_ON_ERROR));
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($dir);
    }
}
