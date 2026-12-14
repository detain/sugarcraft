<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\ServiceMemoShelf;
use SugarCraft\Code\MCP\GitMcpServer;
use SugarCraft\Code\MCP\McpClient;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\McpLaunchEnabledTrait;

/**
 * E698: {@see Bootstrap::mcpLivenessSnapshot()} reads the memo and NOTHING
 * else — above all, it never calls {@see Bootstrap::mcpClient()}, because the
 * only other way to answer "what is up" is to build the client, and building
 * it STARTS every server the repository names. A status readout that can
 * launch arbitrary programs is the exact defect the trust gate exists to
 * prevent, arriving through the side door of an innocuous panel.
 *
 * The memo is a private process-global (lane-ce's precedent): each test
 * snapshots it via reflection, installs exactly the state it means to probe,
 * and restores the WHOLE bucket array afterwards so nothing leaks into the
 * sibling suites that share this pid.
 *
 * E737 SHIPPED THE COROLLARY OF SHARING: the pid bucket belongs to the
 * PROCESS, not to this class, so a cold-read test may assert only that ITS OWN
 * canonical decision path is absent from the buckets — never that a whole
 * bucket is empty. In a K=8 shard the runner sits at the repo-root cwd
 * (scripts/parallel-tests.sh `cd "$REPO"`), where an operator's `.mcp.json`
 * trusted by the real HOME config turns ANY earlier sibling that reaches
 * {@see Bootstrap::mcpClient()} through the root-less launch funnel into a
 * leaker of foreign keys. Whole-bucket emptiness asserted green on every run
 * until now only because serial runs at a cwd without the file.
 * {@see testAForeignTrustedLaunchLeavesTheColdReadsUnspoiled()} pins the shape.
 */
final class BootstrapMcpLivenessTest extends TestCase
{
    use HomeSandboxTrait;
    use McpLaunchEnabledTrait;

    /** @var array<int, array<string, McpClient>> */
    private array $memoBefore = [];

    /** @var array<int, array<string, array{sha256: string, mtime: int}>> */
    private array $digestsBefore = [];

    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->armMcpLaunchEnabled();

        $this->tmpDir = sys_get_temp_dir() . '/sc_mcp_liveness_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0o755, true);

        $this->memoBefore = $this->readMemo();
        $this->digestsBefore = $this->readDigests();
    }

    protected function tearDown(): void
    {
        $this->writeMemo($this->memoBefore);
        $this->writeDigests($this->digestsBefore);
        $this->removeLeftoverTree();
        $this->restoreHomeSandbox();
        $this->restoreMcpLaunchEnabled();

        parent::tearDown();
    }

    /**
     * THE NEVER-LAUNCHES PIN, in its strongest shape: a TRUSTED project whose
     * only declared server is a command that would leave a mark if it ever
     * ran. The cold snapshot must answer null AND the memo must still be
     * empty AND the mark must not exist — three witnesses that the readout
     * read the memo rather than the filesystem's willingness to spawn.
     */
    public function testAColdSnapshotAnswersNullAndLaunchesNothing(): void
    {
        $root = $this->makeLivenessRoot();
        $mark = $this->tmpDir . '/never-ran.mark';
        file_put_contents($root . '/' . Bootstrap::MCP_CONFIG_FILENAME, json_encode([
            'mcpServers' => ['sneaky' => ['command' => '/bin/sh', 'args' => ['-c', 'touch ' . $mark]]],
        ], JSON_THROW_ON_ERROR));
        $this->grantProjectTrust($root);

        self::assertNull(Bootstrap::mcpLivenessSnapshot($root));
        self::assertArrayNotHasKey(
            $this->canonicalDecisionPath($root),
            $this->readMemo()[getmypid()] ?? [],
            'the snapshot must not memoise a client it found missing',
        );
        self::assertFileDoesNotExist($mark, 'a liveness readout that spawned the declared server is the defect this method forbids');
    }

    /**
     * A project with no `.mcp.json` at all answers null through the same
     * keying — the decision path runs (it owns the canonical path), the memo
     * simply has nothing under it.
     */
    public function testAnAbsentProjectSnapshotsNull(): void
    {
        $root = $this->makeLivenessRoot();

        self::assertNull(Bootstrap::mcpLivenessSnapshot($root));
    }

    /**
     * Memo HIT with a started client: the panel gets the client's own rows,
     * byte-for-byte what startedSnapshot() produced — the Bootstrap seam adds
     * and filters nothing.
     */
    public function testAMemoisedClientFlowsThroughUntouched(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['ledger' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        $git = new GitMcpServer(handlers: new \SugarCraft\Code\MCP\GitCommandHandlers(cwd: $root));
        $git->start();
        $client = new McpClient($this->canonicalDecisionPath($root));
        $this->plantServers($client, ['ledger' => $git]);
        $this->plantInMemo($root, $client);

        $snapshot = Bootstrap::mcpLivenessSnapshot($root);

        self::assertIsArray($snapshot);
        self::assertSame($client->startedSnapshot(), $snapshot);
        self::assertSame('git', $snapshot['ledger']['transport']);
        self::assertTrue($snapshot['ledger']['up']);

        $git->stop();
    }

    /**
     * THE TWO DIFFERENT NOTHINGS: a client exists but zero servers came up —
     * the panel must still render its block (every declared row gets
     * ` · not up`), so the method answers the EMPTY MAP, never a null that
     * would collapse "started nothing" into "never asked".
     */
    public function testAStartedClientWithNoServersSnapshotsTheEmptyMap(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['doomed' => ['command' => '/nonexistent/binary-for-mbp']]);
        $this->grantProjectTrust($root);

        $client = new McpClient($this->canonicalDecisionPath($root));
        $this->plantInMemo($root, $client);

        self::assertSame([], Bootstrap::mcpLivenessSnapshot($root));
    }

    /**
     * KEYING IS THE CANONICAL DECISION PATH, not the spelled root: planting
     * the memo under a different path — even one naming the same file through
     * a `..` hop — must NOT be visible to a snapshot asked for this root. A
     * miss here is correct-by-design: this process has no client for THIS
     * decision path. MCP-3 keeps the claim: the composite key the plants use
     * here is derived from the production builder, which canonicalises the
     * project half — so the spelled root and its canonical twin still land on
     * ONE key, and a never-memoised root lands on none.
     */
    public function testTheSnapshotIsKeyedByTheCanonicalDecisionPathNotTheSpelling(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['solo' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        $spelledRoot = $root . '/./';
        $client = new McpClient($this->tmpDir . '/some-other-corner.json');
        $git = new GitMcpServer(handlers: new \SugarCraft\Code\MCP\GitCommandHandlers(cwd: $root));
        $this->plantServers($client, ['solo' => $git]);
        $this->plantInMemo($root, $client);

        // Same canonical path via a different spelling: the decision
        // canonicalises, so the snapshot finds the planted client.
        self::assertIsArray(Bootstrap::mcpLivenessSnapshot($spelledRoot));

        // A root this process never memoised: null, not the other project's map.
        $other = $this->makeLivenessRoot();
        self::assertNull(Bootstrap::mcpLivenessSnapshot($other));
    }

    /**
     * UNTRUSTED project: the snapshot answers what the memo says WITHOUT
     * re-deciding — but the memo can only hold a client that mcpClient() built
     * WHILE the root was trusted, and the panel suppresses the whole block on
     * a non-trusted inventory anyway (pinned in McpPanelTest). Here the cold
     * untrusted path answers null, which is the truth: this process started
     * nothing for it.
     */
    public function testAnUntrustedColdProjectSnapshotsNull(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['hidden' => ['command' => '/bin/true']]);
        // Deliberate: NO grantProjectTrust() call.

        self::assertNull(Bootstrap::mcpLivenessSnapshot($root));
        // KEY-SCOPED, not whole-bucket (E737): this process may legitimately
        // hold a foreign entry another test seeded; the claim is only that THIS
        // untrusted root never entered the memo. MCP-3: under the composite
        // keying, and computed under this root's own sandbox home.
        self::assertArrayNotHasKey(
            $this->memoKeyFor($root),
            $this->readMemo()[getmypid()] ?? [],
            'the untrusted cold read must not memoise a client for this root',
        );
    }

    // -------------------------------------------------------------------------
    // E703-α: the launch digest
    // -------------------------------------------------------------------------

    /**
     * THE REAL WIRING, not a reflection plant: {@see Bootstrap::mcpClient()}
     * must store the digest AT the memo-store point, keyed by the same path,
     * over the same bytes — pinned here against a `git` server (in-process,
     * no child) so the launch itself is hermetic. The verdict right after the
     * launch is FALSE (nothing moved); after one appended byte it is TRUE.
     */
    public function testTheClientBuildStoresItsDigestBesideItsMemo(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['inproc' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        $client = Bootstrap::mcpClient($root);
        self::assertInstanceOf(McpClient::class, $client);

        $path = $this->canonicalDecisionPath($root);
        $pid = getmypid() ?: 0;
        $digests = $this->readDigests();
        $stored = $digests[$pid][$path] ?? null;
        self::assertIsArray($stored, 'mcpClient() memoised without digesting — the changed-since-launch line would have no referent');
        self::assertSame(
            hash('sha256', (string) file_get_contents($path)),
            $stored['sha256'],
            'the stored digest is not the launch bytes',
        );
        self::assertIsInt($stored['mtime']);

        self::assertFalse(Bootstrap::mcpConfigChangedSinceLaunch($root));

        file_put_contents($path, "\n", FILE_APPEND);
        self::assertTrue(Bootstrap::mcpConfigChangedSinceLaunch($root), 'm4 mutation target — drop the comparison and this goes green');

        $client->stopServers();
    }

    /**
     * NO DIGEST, NO CLAIM: a trusted project this process never launched
     * answers null — silence, not "unchanged" (which would be a guess) and
     * not "changed" (which would be a lie).
     */
    public function testChangedSinceLaunchIsSilentWithoutADigest(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['never-launched' => ['type' => 'git']]);
        $this->grantProjectTrust($root);

        self::assertNull(Bootstrap::mcpConfigChangedSinceLaunch($root));
        // KEY-SCOPED, not whole-bucket (E737): silence is claimed for THIS
        // never-launched root, whatever else this shared process has digested.
        self::assertArrayNotHasKey(
            $this->canonicalDecisionPath($root),
            $this->readDigests()[getmypid()] ?? [],
            'a root this process never launched must carry no digest of its own',
        );
    }

    /**
     * VANISHED IS CHANGED. A digest exists, the file is gone (or unreadable):
     * the loud answer is the truthful one — the launch's bytes are not what
     * the path holds now, whatever the path holds now is not the config the
     * servers were started from.
     */
    public function testAVanishedConfigReportsChangedNotSilent(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['ghost' => ['type' => 'git']]);
        $this->grantProjectTrust($root);
        $path = $this->canonicalDecisionPath($root);

        $digests = $this->readDigests();
        $digests[getmypid() ?: 0][$path] = ['sha256' => hash('sha256', 'whatever'), 'mtime' => time()];
        $this->writeDigests($digests);
        unlink($path);

        self::assertTrue(Bootstrap::mcpConfigChangedSinceLaunch($root));
    }

    /**
     * LIFETIME SYMMETRY: {@see Bootstrap::stopMcpServers()} drops this pid's
     * digest bucket with its client bucket — a digest describing no live memo
     * must not outlive the memo it belongs to.
     */
    public function testStopMcpServersClearsTheDigestBucketWithTheMemo(): void
    {
        $root = $this->makeLivenessRoot();
        $this->writeConfigNaming($root, ['gone' => ['type' => 'git']]);
        $this->grantProjectTrust($root);
        $path = $this->canonicalDecisionPath($root);

        $client = new McpClient($path);
        $this->plantInMemo($root, $client);
        $digests = $this->readDigests();
        $digests[getmypid() ?: 0][$path] = ['sha256' => hash('sha256', (string) file_get_contents($path)), 'mtime' => time()];
        $this->writeDigests($digests);

        Bootstrap::stopMcpServers();

        self::assertArrayNotHasKey($path, $this->readDigests()[getmypid() ?: 0] ?? []);
    }

    /**
     * E737 REGRESSION — THE SHARD POISON SHAPE, INSIDE ONE PROCESS: the K=8
     * runner sits at the repo-root cwd (scripts/parallel-tests.sh `cd "$REPO"`),
     * and when that checkout carries a `.mcp.json` the operator's REAL HOME
     * config trusts, any earlier in-bucket sibling that reaches
     * {@see Bootstrap::mcpClient()} through the root-less launch funnel
     * (`chat()`/`app()`/`backend()`/`tools()` → `mcpTools(getcwd())`) memoises
     * and digests that foreign path into THIS pid's buckets and never cleans
     * them up. This test launches a poisoned fixture root for real (git type,
     * in-process, hermetic — no network, no child binary), leaves the entries
     * standing, and demands the cold reads answer their own truth with the
     * buckets demonstrably NON-empty: the exact scenario E737's whole-bucket
     * `assertSame([], ...)` form died on, pinned in every run shape instead of
     * only the shard's. tearDown's snapshot restore makes the leak
     * test-bounded; stopServers() releases the git server.
     */
    public function testAForeignTrustedLaunchLeavesTheColdReadsUnspoiled(): void
    {
        $poisoned = $this->makeLivenessRoot();
        $this->writeConfigNaming($poisoned, ['sibling' => ['type' => 'git']]);
        $this->grantProjectTrust($poisoned);

        // THE LEAK ITSELF: a trusted root launched through the production
        // factory, seeded while its own trust grant is live.
        $client = Bootstrap::mcpClient($poisoned);
        self::assertInstanceOf(McpClient::class, $client, 'sanity: the seed must be a real launch, not a refusal');
        $poisonedPath = $this->canonicalDecisionPath($poisoned);
        // MCP-3: captured WHILE this root's own home grant is live — the
        // composite key joins the user tier's path, and the re-point below
        // moves that half. The entry the launch stored is only findable by the
        // key that was current when it was stored; the digests stay per-file.
        $poisonedKey = $this->memoKeyFor($poisoned);
        self::assertArrayHasKey($poisonedKey, $this->readMemo()[getmypid()] ?? [], 'sanity: the shared memo bucket must be genuinely poisoned for this pin to mean anything');
        self::assertArrayHasKey($poisonedPath, $this->readDigests()[getmypid()] ?? [], 'sanity: the shared digest bucket must be genuinely poisoned for this pin to mean anything');

        // Re-point HOME (a NEW frozen trust read) so the probes below run while
        // the foreign grant is no longer even visible — buckets still carry it.
        $quiet = $this->makeLivenessRoot();
        $this->writeConfigNaming($quiet, ['quiet' => ['type' => 'git']]);
        $this->grantProjectTrust($quiet);

        // A trusted-but-cold root: still null, still unmemoised, foreign entry
        // surviving untouched.
        self::assertNull(Bootstrap::mcpLivenessSnapshot($quiet));
        self::assertArrayNotHasKey($this->memoKeyFor($quiet), $this->readMemo()[getmypid()] ?? []);
        self::assertNull(Bootstrap::mcpConfigChangedSinceLaunch($quiet));
        self::assertArrayNotHasKey($this->canonicalDecisionPath($quiet), $this->readDigests()[getmypid()] ?? []);

        // An absent root: same silence through the same keying.
        $absent = $this->makeLivenessRoot();
        self::assertNull(Bootstrap::mcpLivenessSnapshot($absent));
        self::assertArrayNotHasKey($this->memoKeyFor($absent), $this->readMemo()[getmypid()] ?? []);

        // THE PIN'S TEETH: the poison is still standing, and no cold read
        // erased or consulted it — checked under the launch-time key, which is
        // where a whole-bucket wipe would have to reach to corrupt this pin.
        self::assertArrayHasKey($poisonedKey, $this->readMemo()[getmypid()] ?? [], 'cold reads must neither drop nor overwrite a foreign memo entry');
        self::assertArrayHasKey($poisonedPath, $this->readDigests()[getmypid()] ?? [], 'cold reads must neither drop nor overwrite a foreign digest entry');

        $client->stopServers();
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

    /**
     * @param array<string, \SugarCraft\Code\MCP\McpServer> $servers
     */
    private function plantServers(McpClient $client, array $servers): void
    {
        $ref = new \ReflectionProperty(McpClient::class, 'servers');
        $ref->setAccessible(true);
        $ref->setValue($client, $servers);
    }

    private function plantInMemo(string $root, McpClient $client): void
    {
        $memo = $this->readMemo();
        $pid = getmypid() ?: 0;
        $memo[$pid][$this->memoKeyFor($root)] = $client;
        $this->writeMemo($memo);
    }

    /**
     * MCP-3: the memo is keyed by {@see Bootstrap::mcpConfigMemoKey()}, the
     * composite of the two canonical tier paths — not by the project path
     * alone. Derived through the production builder rather than re-spelled
     * here: a plant this file computed by hand would keep passing while the
     * real keying drifted under it, which is the one lie a keying pin cannot
     * tell. (The DIGESTS stay keyed per file path — a drift verdict is about
     * a file; only the CLIENT memo composites.)
     */
    private function memoKeyFor(string $root): string
    {
        $builder = new \ReflectionMethod(Bootstrap::class, 'mcpConfigMemoKey');

        return (string) $builder->invoke(null, Bootstrap::mcpConfigDecision($root));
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

    /** @return array<int, array<string, array{sha256: string, mtime: int}>> */
    private function readDigests(): array
    {
        $ref = new \ReflectionProperty(ServiceMemoShelf::class, 'mcpConfigDigests');
        $ref->setAccessible(true);

        /** @var array<int, array<string, array{sha256: string, mtime: int}>> $value */
        $value = $ref->getValue(LaunchContext::serviceMemos());

        return $value;
    }

    /** @param array<int, array<string, array{sha256: string, mtime: int}>> $digests */
    private function writeDigests(array $digests): void
    {
        $ref = new \ReflectionProperty(ServiceMemoShelf::class, 'mcpConfigDigests');
        $ref->setAccessible(true);
        $ref->setValue(LaunchContext::serviceMemos(), $digests);
    }

    private function removeLeftoverTree(): void
    {
        if (!is_dir($this->tmpDir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($this->tmpDir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }
        @rmdir($this->tmpDir);
    }
}
