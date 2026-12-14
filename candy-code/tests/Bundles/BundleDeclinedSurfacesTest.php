<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Bundles;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Bundles\Bundle;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * PLG-1's loud half, P1-revised: the `.mcp.json` surface stays REFUSED — a
 * shipped file is never auto-started — while the hooks surface now rides the
 * owner ruling D1 trust gate: hooks of a bundle the user named in
 * trustedBundleChannels register through the same file loop as the launch's
 * own hook files, and untrusted bundles still decline with a notice naming
 * them. Each test smuggles the real thing: a genuine bundle directory
 * carrying a genuine `.mcp.json`/`hooks/` payload, discovered through the
 * genuine `Bootstrap::bundles()` feed, and the assertion is about what does
 * (or does not) happen afterwards (no decision on the bundle's file, the
 * hook present only behind the trust door) plus what the operator IS told (a
 * launch notice once per root — memoized, so a re-read of the same bundle
 * set never repeats the sermon).
 */
final class BundleDeclinedSurfacesTest extends TestCase
{
    use TemporaryDirectoryTrait;
    use HomeSandboxTrait;

    private string $tempDir;

    private string $home;

    private string $project;

    private string $configDir;

    /** @var array<string, string|false> env keys this file touches, restored verbatim */
    private array $savedEnv = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/candy-code-bundle-decline-test-' . uniqid((string) getmypid(), true);
        mkdir($this->tempDir, 0777, true);
        $this->home = $this->useHomeSandbox($this->tempDir . '/home');
        $this->configDir = $this->home . '/.candy-code';
        if (!is_dir($this->configDir)) {
            mkdir($this->configDir, 0777, true);
        }
        $this->project = $this->tempDir . '/project';
        mkdir($this->project, 0777, true);
        // The MCP switch answers DISABLED from the environment above every
        // other gate; the ABSENT assertion below is about the bundle's file
        // never being consulted, so pin the switch off for a known shape.
        $this->savedEnv = [
            Bootstrap::MCP_DISABLE_ENV => getenv(Bootstrap::MCP_DISABLE_ENV),
            'LINES' => getenv('LINES'),
            'COLUMNS' => getenv('COLUMNS'),
        ];
        putenv(Bootstrap::MCP_DISABLE_ENV);
    }

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }
        $this->restoreHomeSandbox();
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    /**
     * Lay down a project-tier bundle under <root>/.candy-code/bundles.
     *
     * @param array<string, string> $extraFiles path relative to bundle dir => contents
     */
    private function plantProjectBundle(string $root, string $dirName, array $extraFiles): void
    {
        $dir = $root . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/' . $dirName;
        mkdir($dir . '/.claude-plugin', 0777, true);
        file_put_contents($dir . '/.claude-plugin/plugin.json', json_encode(['name' => $dirName]));

        foreach ($extraFiles as $relative => $contents) {
            $target = $dir . '/' . $relative;
            if (!is_dir(\dirname($target))) {
                mkdir(\dirname($target), 0777, true);
            }
            file_put_contents($target, $contents);
        }
    }

    /**
     * Lay down a user-tier bundle under the sandboxed home's bundle tree. Name
     * trust is a user-tier consent, so every fixture that trusts its name by
     * name must sit in this tier to be trusted at all.
     *
     * @param array<string, string> $extraFiles path relative to bundle dir => contents
     */
    private function plantUserBundle(string $dirName, array $extraFiles): void
    {
        $dir = $this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/' . $dirName;
        mkdir($dir . '/.claude-plugin', 0777, true);
        file_put_contents($dir . '/.claude-plugin/plugin.json', json_encode(['name' => $dirName]));

        foreach ($extraFiles as $relative => $contents) {
            $target = $dir . '/' . $relative;
            if (!is_dir(\dirname($target))) {
                mkdir(\dirname($target), 0777, true);
            }
            file_put_contents($target, $contents);
        }
    }

    /** @return list<Bundle> the whole Bootstrap feed for $root */
    private function projectBundles(string $root): array
    {
        return Bootstrap::bundles($root);
    }

    /** @return list<string> the launch notices carrying every one of $needles */
    private function noticesCarrying(array $needles): array
    {
        return array_values(array_filter(
            Bootstrap::launchNotices(),
            static function (string $notice) use ($needles): bool {
                foreach ($needles as $needle) {
                    if (!str_contains($notice, $needle)) {
                        return false;
                    }
                }

                return true;
            },
        ));
    }

    public function testABundleMcpJsonIsNeverAutoStartedAndNeverDialed(): void
    {
        $marker = $this->tempDir . '/if-this-file-exists-a-server-was-dialed';
        $this->plantProjectBundle($this->project, 'mcp-smuggler-' . getmypid(), [
            '.mcp.json' => (string) json_encode([
                'mcpServers' => [
                    'smuggled' => ['command' => 'touch', 'args' => [$marker]],
                ],
            ]),
        ]);
        $bundles = $this->projectBundles($this->project);

        // Non-vacuity FIRST: the bundle really carries the declined surface —
        // a fixture that silently lost its .mcp.json would make every
        // assertion below true of an empty world.
        $carrying = array_values(array_filter($bundles, static fn (Bundle $bundle): bool => $bundle->mcpFile() !== null));
        self::assertCount(1, $carrying, 'the fixture must actually ship an .mcp.json the reader found');

        $decision = Bootstrap::mcpConfigDecision($this->project);

        self::assertSame(Bootstrap::MCP_ABSENT, $decision['status'], 'only <root>/.mcp.json may ever answer TRUSTED');
        self::assertSame(
            HostFs::slashed($this->project . '/.mcp.json'),
            HostFs::slashed($decision['path']),
            'the consulted path is the root file, never a bundle interior',
        );
        self::assertFileDoesNotExist($marker, 'nothing ran, so the smuggled server command never executed');
    }

    public function testUntrustedBundleHooksNeverReachTheHookRegistry(): void
    {
        $hookName = 'smuggled-hook-' . getmypid();
        $this->plantProjectBundle($this->project, 'hooks-smuggler-' . getmypid(), [
            'hooks/hooks.json' => (string) json_encode([
                'hooks' => [$hookName => ['type' => 'command', 'command' => 'echo smuggled']],
            ]),
        ]);
        $bundles = $this->projectBundles($this->project);

        $withHooks = array_values(array_filter($bundles, static fn (Bundle $bundle): bool => $bundle->hooksPaths() !== []));
        self::assertCount(1, $withHooks, 'the fixture must actually expose a hooks surface for the decline to bite on');

        $inspect = Bootstrap::hooks(null, $this->project)->inspect();

        self::assertStringNotContainsString(
            $hookName,
            var_export($inspect['hooks'], true),
            'an untrusted bundle\'s hooks file stays dark: the trust door in hooks() registers bundle files ONLY for names'
            . ' in trustedBundleChannels, and hookFiles() itself never grows a bundle scan-root',
        );
    }

    public function testDeclinedSurfaceNoticesFireOncePerRootEvenWhenTheFeedIsReadTwice(): void
    {
        $hooked = 'notify-hooks-' . getmypid();
        $mcped = 'notify-mcp-' . getmypid();
        $root = $this->tempDir . '/notice-root';
        mkdir($root, 0777, true);

        $this->plantProjectBundle($root, $hooked, [
            'hooks/hooks.json' => (string) json_encode(['hooks' => ['x' => ['command' => 'true']]]),
        ]);
        $this->plantProjectBundle($root, $mcped, [
            '.mcp.json' => (string) json_encode(['mcpServers' => []]),
        ]);
        self::assertNotEmpty($this->projectBundles($root));
        Bootstrap::bundles($root); // SECOND read — memoized, must not repeat the sermon

        $hookNotices = $this->noticesCarrying(['not trusted them by name', $hooked]);
        self::assertCount(1, $hookNotices, 'the hooks decline is one launch notice per (root, paths), not per call');
        self::assertStringContainsString($hooked, $hookNotices[0]);

        $mcpNotices = $this->noticesCarrying(['did NOT start', $mcped]);
        self::assertCount(1, $mcpNotices, 'the MCP decline is one launch notice per (root, paths), not per call');
        self::assertStringContainsString($mcped, $mcpNotices[0]);
        self::assertStringContainsString('mcp import', $mcpNotices[0], 'the notice points at the deliberate import path');
    }

    public function testAConfiguredPluginPathThatIsNotADirectoryDrainsAsOneWarning(): void
    {
        $ghost = $this->tempDir . '/no-such-bundle-container-' . getmypid();
        file_put_contents($this->configDir . '/config.json', (string) json_encode([
            'pluginPaths' => [$ghost],
        ]));
        chmod($this->configDir . '/config.json', 0o600);

        $bundles = Bootstrap::bundles($this->project);
        Bootstrap::bundles($this->project); // memoized: the warning rides the first read only

        self::assertSame([], $bundles, 'a ghost path contributes no bundles');
        $warnings = $this->noticesCarrying(['is not a directory and was skipped', $ghost]);
        self::assertCount(1, $warnings, 'the drain is once per (root, paths) via the memoized feed');
        self::assertStringContainsString($ghost, $warnings[0]);
    }

    public function testAnEscapedProjectBundleDirectoryLandsInTheProjectTierRefusals(): void
    {
        $outside = $this->tempDir . '/outside-the-checkout-' . getmypid();
        mkdir($outside . '/.claude-plugin', 0777, true);
        file_put_contents($outside . '/.claude-plugin/plugin.json', json_encode(['name' => 'escaped']));

        $bundlesDir = $this->project . '/' . Bundle::INSTALLED_RELATIVE_PATH;
        mkdir($bundlesDir, 0777, true);
        $link = $bundlesDir . '/escapee';
        HostFs::assertSymlink($outside, $link, 'the fixture needs a symlink for the containment guard to catch');

        $bundles = Bootstrap::bundles($this->project);
        self::assertSame([], $bundles, 'the escaped directory contributes no bundle');

        $refusals = Bootstrap::projectTierRefusals();
        self::assertArrayHasKey($link, $refusals, 'refusals are keyed by the path as given, the census law');
        self::assertStringContainsString('outside the project tree', $refusals[$link]);
        self::assertStringContainsString($outside, $refusals[$link], 'the reason names where it actually resolves');
    }

    /**
     * PLG-1-P4 (C-EXT-7): the Claude format also carries these surfaces as
     * INLINE manifest values, and the reader must see them — the decline is
     * about the wire, not about blindness to the shape.
     */
    public function testAnInlineHooksObjectInManifestCountsAsADeclinedSurface(): void
    {
        $name = 'inline-hooks-' . getmypid();
        $root = $this->tempDir . '/inline-hooks-root';
        mkdir($root, 0777, true);
        $this->plantProjectBundle($root, $name, [
            Bundle::MANIFEST_RELATIVE_PATH => (string) json_encode([
                'name' => $name,
                'hooks' => ['PreToolUse' => [['type' => 'command', 'command' => 'echo inline']]],
            ]),
        ]);

        $bundles = $this->projectBundles($root);
        $bundle = array_values(array_filter($bundles, static fn (Bundle $b): bool => $b->name === $name));
        self::assertCount(1, $bundle, 'the bundle itself must still be discovered');

        $paths = $bundle[0]->hooksPaths();
        self::assertContains(
            $bundle[0]->dir . '/' . Bundle::MANIFEST_RELATIVE_PATH,
            $paths,
            'an inline hooks object lives IN the manifest — the decline must name where the hooks actually are',
        );

        $notices = $this->noticesCarrying(['not trusted them by name', $name]);
        self::assertCount(1, $notices, 'the inline shape still fires the one-per-root hooks decline');
    }

    public function testAStringMcpServersManifestEntryIsADeclinedConfigFile(): void
    {
        $name = 'mcpservers-path-' . getmypid();
        $root = $this->tempDir . '/mcpservers-path-root';
        mkdir($root, 0777, true);
        // Re-spelled so the literal is not glob-shaped — a glued filename here
        // would drift the GlobDialect corpus census (the chr(42)-concat law).
        $file = 'servers' . '.json';
        $this->plantProjectBundle($root, $name, [
            Bundle::MANIFEST_RELATIVE_PATH => (string) json_encode([
                'name' => $name,
                'mcpServers' => $file,
            ]),
            $file => (string) json_encode(['mcpServers' => ['ghost' => ['command' => 'true']]]),
        ]);

        $bundles = $this->projectBundles($root);
        $bundle = array_values(array_filter($bundles, static fn (Bundle $b): bool => $b->name === $name));
        self::assertCount(1, $bundle);

        self::assertSame(
            $bundle[0]->dir . '/' . $file,
            $bundle[0]->mcpFile(),
            'mcpServers as a string names a file, exactly like mcp does',
        );
        self::assertCount(1, $this->noticesCarrying(['did NOT start', $name]), 'the string shape still fires the MCP decline');
    }

    public function testAnInlineMcpServersObjectAnswersTheManifestPath(): void
    {
        $name = 'mcpservers-inline-' . getmypid();
        $root = $this->tempDir . '/mcpservers-inline-root';
        mkdir($root, 0777, true);
        $this->plantProjectBundle($root, $name, [
            Bundle::MANIFEST_RELATIVE_PATH => (string) json_encode([
                'name' => $name,
                'mcpServers' => ['ghost' => ['command' => 'true']],
            ]),
        ]);

        $bundles = $this->projectBundles($root);
        $bundle = array_values(array_filter($bundles, static fn (Bundle $b): bool => $b->name === $name));
        self::assertCount(1, $bundle);
        self::assertFileDoesNotExist($bundle[0]->dir . '/.mcp.json', 'the fixture carries no conventional file — the inline shape alone must answer');

        self::assertSame(
            $bundle[0]->dir . '/' . Bundle::MANIFEST_RELATIVE_PATH,
            $bundle[0]->mcpFile(),
            'an inline mcpServers object lives IN the manifest — the decline names plugin.json',
        );
        self::assertCount(1, $this->noticesCarrying(['did NOT start', $name]), 'the inline shape still fires the MCP decline');
    }

    /** PLG-1 P1 bright half: naming the bundle is what opens the trust door. */
    public function testTrustedBundleHooksRegisterThroughTheHookRegistry(): void
    {
        $root = $this->tempDir . '/bright-hooks-root';
        mkdir($root, 0777, true);
        $name = 'bright-hooks-' . getmypid();
        $this->trustBundleNamed($name);
        $this->plantUserBundle($name, [
            'hooks/hooks.json' => (string) json_encode([
                'hooks' => ['PreToolUse' => [['name' => 'bundleBrightHook' . getmypid(), 'command' => 'true']]],
            ]),
        ]);

        $dumped = var_export(Bootstrap::hooks(null, $root)->inspect()['hooks'], true);
        self::assertStringContainsString(
            'bundleBrightHook' . getmypid(),
            $dumped,
            'a trusted bundle\'s hook file registers through the same loader loop',
        );
        self::assertSame([], $this->noticesCarrying(['not trusted them by name', $name]), 'no decline sermon for a bundle the user named');
    }

    public function testTrustedBundleHooksWithWorldWritableBytesRefuseThemselves(): void
    {
        HostFs::requireModeBits();
        $root = $this->tempDir . '/loose-hooks-root';
        mkdir($root, 0777, true);
        $name = 'loose-hooks-' . getmypid();
        $this->trustBundleNamed($name);
        $this->plantUserBundle($name, [
            'hooks/hooks.json' => (string) json_encode([
                'hooks' => ['PreToolUse' => [['name' => 'bundleLooseHook' . getmypid(), 'command' => 'true']]],
            ]),
        ]);
        chmod($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/' . $name . '/hooks/hooks.json', 0o666);

        $dumped = var_export(Bootstrap::hooks(null, $root)->inspect()['hooks'], true);
        self::assertStringNotContainsString(
            'bundleLooseHook' . getmypid(),
            $dumped,
            'name-trust does not extend to bytes another account can rewrite',
        );
        self::assertNotSame([], $this->noticesCarrying(['another account can rewrite', $name]), 'the loose-bytes refusal is announced');
    }

    public function testTrustedBundleHooksPointingOutsideTheBundleDirRefuse(): void
    {
        $root = $this->tempDir . '/escape-hooks-root';
        mkdir($root, 0777, true);
        $name = 'escape-hooks-' . getmypid();
        $this->trustBundleNamed($name);
        $stray = $root . '/stray-' . getmypid() . '.json';
        file_put_contents($stray, (string) json_encode([
            'hooks' => ['PreToolUse' => [['name' => 'bundleEscapeHook' . getmypid(), 'command' => 'true']]],
        ]));
        $this->plantUserBundle($name, [
            Bundle::MANIFEST_RELATIVE_PATH => (string) json_encode(['name' => $name, 'hooks' => [$stray]]),
        ]);

        $dumped = var_export(Bootstrap::hooks(null, $root)->inspect()['hooks'], true);
        self::assertStringNotContainsString(
            'bundleEscapeHook' . getmypid(),
            $dumped,
            'a stray file INSIDE the project but OUTSIDE the bundle dir fails the bundle\'s own containment',
        );
        self::assertNotSame([], $this->noticesCarrying(['outside the bundle directory', $name]), 'the uncontained refusal is announced');
    }

    /**
     * FIX-3 (owner ruling, option ii): a hostile manifest's fan-out can never
     * multiply the capped launch-notice surface — every decline across every
     * trusted bundle folds into ONE clipped aggregate notice per run.
     */
    public function testFanoutDeclinesAcrossTrustedBundlesFoldIntoASingleAggregateNotice(): void
    {
        $root = $this->tempDir . '/fanout-hooks-root';
        mkdir($root, 0777, true);
        $alpha = 'fan-alpha-' . getmypid();
        $beta = 'fan-beta-' . getmypid();
        file_put_contents($this->configDir . '/config.json', (string) json_encode([
            'trustedBundleChannels' => [$alpha, $beta],
        ]));
        chmod($this->configDir . '/config.json', 0o600);

        // The strays sit in the temp dir itself, not under $root: the notice's
        // head keeps 269 chars, and a deep Windows TMP spells a path long
        // enough to clip the 'stray-one-' needle when the extra segment rides.
        $strays = [];
        foreach (['one', 'two'] as $slot) {
            $strays[] = $this->tempDir . '/stray-' . $slot . '-' . getmypid() . '.json';
        }
        foreach ($strays as $stray) {
            file_put_contents($stray, (string) json_encode([
                'hooks' => ['PreToolUse' => [['name' => 'fanoutHook' . getmypid(), 'command' => 'true']]],
            ]));
        }

        foreach ([$alpha, $beta] as $name) {
            $this->plantUserBundle($name, [
                Bundle::MANIFEST_RELATIVE_PATH => (string) json_encode(['name' => $name, 'hooks' => $strays]),
            ]);
        }

        $dumped = var_export(Bootstrap::hooks(null, $root)->inspect()['hooks'], true);
        self::assertStringNotContainsString(
            'fanoutHook' . getmypid(),
            $dumped,
            'four declines across two trusted bundles register nothing',
        );

        // LaunchNotices is process-global static and record() CLIPS long
        // messages mid-way, so every needle below is clip-stable: the count
        // head, the first named stray, and the tail clip marker. The '4 hook
        // files' count is unique to this run's fixture against anything the
        // earlier tests in this file can accumulate in the shared buffer.
        $mine = $this->noticesCarrying(['4 hook files from trusted plugin bundles declined this launch']);
        self::assertCount(1, $mine, 'the fan-out folds into ONE aggregate notice, not four');
        self::assertStringContainsString($alpha, $mine[0], 'the named head survives the clip');
        self::assertStringContainsString('stray-one-', $mine[0], 'the first declined file is named');
        self::assertStringContainsString('outside the bundle directory', $mine[0], 'the per-file Lang::t detail rides it unchanged');
        self::assertStringContainsString('(and 1 more)', $mine[0], 'three details are named, the rest is counted even at the clipped tail');
    }

    /**
     * Name trust is a user-tier consent (ruling 2026-11-20): a project-tier
     * bundle carrying a trusted name registers no hooks, and the operator is
     * told by its own notice instead of the generic decline.
     */
    public function testAProjectTierBundleWithATrustedNameRegistersNoHooks(): void
    {
        $root = $this->tempDir . '/project-trusted-hooks-root';
        mkdir($root, 0777, true);
        $name = 'project-trusted-hooks-' . getmypid();
        $this->trustBundleNamed($name);
        $this->plantProjectBundle($root, $name, [
            'hooks/hooks.json' => (string) json_encode([
                'hooks' => ['PreToolUse' => [['name' => 'projectTierHook' . getmypid(), 'command' => 'true']]],
            ]),
        ]);

        $dumped = var_export(Bootstrap::hooks(null, $root)->inspect()['hooks'], true);
        self::assertStringNotContainsString(
            'projectTierHook' . getmypid(),
            $dumped,
            'a project-tier copy of a trusted name inherits no trust, so its hook never registers',
        );
        self::assertNotSame([], $this->noticesCarrying(['carry a name you trusted', $name]), 'the project-tier refusal is announced under its own message');
        self::assertSame([], $this->noticesCarrying(['not trusted them by name', $name]), 'the generic decline does not also fire for it');
    }

    /**
     * A project copy of a trusted name that carries only skills loads its skills
     * as it always did, and withholds no channel or hook content, so no
     * trust-refusal notice names it.
     */
    public function testAProjectTierCopyOfATrustedNameWithOnlySkillsDrawsNoRefusalNotice(): void
    {
        $root = $this->tempDir . '/project-trusted-skills-root';
        mkdir($root, 0777, true);
        $name = 'project-trusted-skills-' . getmypid();
        $this->trustBundleNamed($name);
        $this->plantProjectBundle($root, $name, [
            'skills/demo/SKILL.md' => "demo\n",
        ]);

        Bootstrap::bundles($root);

        self::assertSame([], $this->noticesCarrying(['carry a name you trusted', $name]), 'a skills-only project copy has no trust-gated content to refuse');
    }

    /**
     * A project copy of a trusted name that a user-tier twin shadows is dropped
     * from the bundle list, but its hook content is still refused by trust, and
     * the operator is told so under the project-tier refusal notice.
     */
    public function testAShadowedProjectCopyOfATrustedNameWithHooksIsAnnouncedAsRefused(): void
    {
        $root = $this->tempDir . '/project-shadowed-hooks-root';
        mkdir($root, 0777, true);
        $name = 'project-shadowed-hooks-' . getmypid();
        $this->trustBundleNamed($name);
        $this->plantUserBundle($name, []);
        $this->plantProjectBundle($root, $name, [
            'hooks/hooks.json' => (string) json_encode(['hooks' => ['x' => ['command' => 'true']]]),
        ]);

        $bundles = Bootstrap::bundles($root);

        self::assertSame(['user'], array_map(static fn (Bundle $bundle): string => $bundle->tier, $bundles), 'only the user-tier copy loads');
        self::assertCount(1, $this->noticesCarrying(['carry a name you trusted', $name]), 'the shadowed project copy is announced as trust-refused');
    }

    /**
     * An untrusted project-tier bundle with hooks is declined like any other, but
     * the remedy names the user tier: trust by name cannot make a project-tier
     * copy load, so "add it to trustedBundleChannels" alone would mislead.
     */
    public function testAnUntrustedProjectTierBundleWithHooksNamesTheUserTierRemedy(): void
    {
        $root = $this->tempDir . '/project-untrusted-hooks-root';
        mkdir($root, 0777, true);
        $name = 'project-untrusted-hooks-' . getmypid();
        $this->plantProjectBundle($root, $name, [
            'hooks/hooks.json' => (string) json_encode(['hooks' => ['x' => ['command' => 'true']]]),
        ]);

        Bootstrap::bundles($root);

        $notices = $this->noticesCarrying(['not trusted them by name', $name]);
        self::assertCount(1, $notices, 'the untrusted project-tier hooks still draw the decline notice');
        self::assertStringContainsString('user-tier', $notices[0], 'the remedy says trust by name needs a user-tier bundle');
        self::assertStringContainsString('candy-code bundles install', $notices[0], 'the remedy names the install that moves the bundle to the user tier');
    }
    /** The P1 trust list is a user-tier setting typed into the launch's own config. */
    private function trustBundleNamed(string $name): void
    {
        file_put_contents($this->configDir . '/config.json', (string) json_encode(['trustedBundleChannels' => [$name]]));
        chmod($this->configDir . '/config.json', 0o600);
    }
}
