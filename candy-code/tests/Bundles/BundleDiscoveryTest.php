<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Bundles;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Bundles\Bundle;
use SugarCraft\Code\Bundles\BundleDiscovery;
use SugarCraft\Code\Tests\Skills\TemporaryDirectoryTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * Tests for BundleDiscovery — the three install roots (project, user, the
 * pluginPaths setting), the quiet-skip/broken-warn split, and the per-tier
 * confinement promise for symlinked bundle directories.
 */
final class BundleDiscoveryTest extends TestCase
{
    use TemporaryDirectoryTrait;
    use HomeSandboxTrait;

    private string $tempDir;

    private string $home;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/candy-code-bundle-discovery-test-' . uniqid((string) getmypid(), true);
        mkdir($this->tempDir, 0777, true);
        // Discovery reads the user tier through HomeDirectory::owned(), so the
        // sandbox must be up before EVERY discover() — otherwise a suite run on
        // a machine that has real ~/.candy-code/bundles invents fixtures.
        $this->home = $this->useHomeSandbox($this->tempDir . '/home');
    }

    protected function tearDown(): void
    {
        $this->restoreHomeSandbox();
        $this->removeDirectory($this->tempDir);
        parent::tearDown();
    }

    /** @param array<string, mixed> $manifest */
    private function writeBundleRoot(string $dir, array $manifest = ['name' => 'x']): void
    {
        mkdir($dir . '/.claude-plugin', 0777, true);
        file_put_contents($dir . '/.claude-plugin/plugin.json', json_encode($manifest));
    }

    public function testNothingInstalledDiscoversNothing(): void
    {
        $discovery = new BundleDiscovery($this->tempDir . '/project');

        self::assertSame([], $discovery->discover());
        self::assertSame([], $discovery->warnings());
    }

    public function testProjectAndUserTiersAreBothFoundAndStamped(): void
    {
        $project = $this->tempDir . '/project';
        $this->writeBundleRoot($project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/repo-bundle', ['name' => 'repo-bundle']);
        $this->writeBundleRoot($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/mine', ['name' => 'mine']);

        $bundles = (new BundleDiscovery($project))->discover();

        $byName = [];

        foreach ($bundles as $bundle) {
            $byName[$bundle->name] = $bundle;
        }

        self::assertSame('project', $byName['repo-bundle']->tier);
        self::assertSame('user', $byName['mine']->tier);
    }

    public function testAPluginPathMayBeABundleOrAContainer(): void
    {
        $lone = $this->tempDir . '/dev/lone-plugin';
        $this->writeBundleRoot($lone, ['name' => 'lone']);

        $container = $this->tempDir . '/dev/bundle-hoard';
        $this->writeBundleRoot($container . '/alpha', ['name' => 'alpha']);
        $this->writeBundleRoot($container . '/beta', ['name' => 'beta']);
        mkdir($container . '/not-a-bundle', 0777, true);

        $bundles = (new BundleDiscovery($this->tempDir . '/project', [$lone, $container]))->discover();

        $names = array_map(static fn (Bundle $b): string => $b->name, $bundles);
        sort($names);

        self::assertSame(['alpha', 'beta', 'lone'], $names, 'a container directory without a manifest is passed over quietly');
    }

    public function testABrokenManifestIsWarnedByNameWhileItsNeighboursLoad(): void
    {
        $root = $this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH;
        mkdir($root . '/broken/.claude-plugin', 0777, true);
        file_put_contents($root . '/broken/.claude-plugin/plugin.json', 'not json at all');
        $this->writeBundleRoot($root . '/healthy', ['name' => 'healthy']);

        $discovery = new BundleDiscovery($this->tempDir . '/project');
        $bundles = $discovery->discover();

        self::assertSame(['healthy'], array_map(static fn (Bundle $b): string => $b->name, $bundles));
        self::assertCount(1, $discovery->warnings());
        self::assertStringContainsString('broken', $discovery->warnings()[0]);
    }

    public function testAProjectBundleThatEscapesTheCheckoutIsRefused(): void
    {
        $project = $this->tempDir . '/checkout';
        $outside = $this->tempDir . '/elsewhere/real-bundle';
        $this->writeBundleRoot($outside, ['name' => 'escaped']);
        mkdir($project . '/' . Bundle::INSTALLED_RELATIVE_PATH, 0777, true);
        HostFs::symlinkOrSkip($outside, $project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/looks-local');

        $discovery = new BundleDiscovery($project);
        $bundles = $discovery->discover();

        self::assertSame([], $bundles, 'a committed symlink may not import a tree from outside the clone');
        $refused = $discovery->refusedDirectories();
        $link = $project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/looks-local';
        self::assertSame([$link], array_keys($refused), 'keyed by the directory as given, not the escape');
        self::assertStringContainsString('outside the project tree', $refused[$link]);
        self::assertStringContainsString($outside, $refused[$link], 'the reason names where it really resolves');
    }

    public function testAManifestLinkedOutsideItsBundleIsWarnedByNameNotDroppedSilently(): void
    {
        $root = $this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH;
        $leak = $this->tempDir . '/dotfiles/plugin.json';
        mkdir(dirname($leak), 0777, true);
        file_put_contents($leak, json_encode(['name' => 'acme']));
        mkdir($root . '/acme/.claude-plugin', 0777, true);
        HostFs::symlinkOrSkip($leak, $root . '/acme/.claude-plugin/plugin.json');
        $this->writeBundleRoot($root . '/healthy', ['name' => 'healthy']);

        $discovery = new BundleDiscovery($this->tempDir . '/project');
        $bundles = $discovery->discover();

        self::assertSame(['healthy'], array_map(static fn (Bundle $b): string => $b->name, $bundles));
        self::assertCount(1, $discovery->warnings(), 'a refused link must not vanish from launch notices');
        self::assertStringContainsString('acme', $discovery->warnings()[0]);
        self::assertStringContainsString('.claude-plugin/plugin.json', $discovery->warnings()[0], 'the warning names the refused link');
        self::assertStringNotContainsString('could not be read or parsed', $discovery->warnings()[0], 'a refused link is not a parse failure');
    }

    public function testARefusedPluginPathBundleIsNotReadAsAContainerOfItsChildren(): void
    {
        $refused = $this->tempDir . '/dev/refused-plugin';
        $leak = $this->tempDir . '/dotfiles/refused-plugin.json';
        mkdir(dirname($leak), 0777, true);
        file_put_contents($leak, json_encode(['name' => 'refused']));
        mkdir($refused . '/.claude-plugin', 0777, true);
        HostFs::symlinkOrSkip($leak, $refused . '/.claude-plugin/plugin.json');
        $this->writeBundleRoot($refused . '/sub', ['name' => 'nested']);

        $discovery = new BundleDiscovery($this->tempDir . '/project', [$refused]);
        $bundles = $discovery->discover();

        self::assertSame([], $bundles, 'a refused bundle root is skipped whole, so its child manifest is never read as a bundle');
        self::assertCount(1, $discovery->warnings(), 'the refused root is named once, not once per child');
        self::assertStringContainsString('.claude-plugin/plugin.json', $discovery->warnings()[0], 'the warning names the refused link');
        self::assertStringNotContainsString('nested', $discovery->warnings()[0], 'the skipped child is never mentioned');
    }

    public function testAnInBundleSymlinkedManifestStillLoads(): void
    {
        $root = $this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/shared-manifest';
        mkdir($root . '/shared', 0777, true);
        file_put_contents($root . '/shared/plugin.json', json_encode(['name' => 'shared-manifest']));
        mkdir($root . '/.claude-plugin', 0777, true);
        HostFs::symlinkOrSkip('../shared/plugin.json', $root . '/.claude-plugin/plugin.json');

        $discovery = new BundleDiscovery($this->tempDir . '/project');
        $bundles = $discovery->discover();

        self::assertSame(['shared-manifest'], array_map(static fn (Bundle $b): string => $b->name, $bundles));
        self::assertSame([], $discovery->warnings());
    }

    public function testAUserBundleMayReachAnywhereInsideHome(): void
    {
        $target = $this->home . '/src/plugins/real-deal';
        $this->writeBundleRoot($target, ['name' => 'real-deal']);
        mkdir($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH, 0777, true);
        HostFs::symlinkOrSkip($target, $this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/linked');

        $bundles = (new BundleDiscovery($this->tempDir . '/project'))->discover();

        self::assertSame(['real-deal'], array_map(static fn (Bundle $b): string => $b->name, $bundles));
    }

    public function testContainerChildrenAreWalkedInSortedOrder(): void
    {
        $container = $this->tempDir . '/hoard';

        foreach (['zeta', 'mid', 'alpha'] as $leaf) {
            $this->writeBundleRoot($container . '/' . $leaf, ['name' => $leaf]);
        }

        $bundles = (new BundleDiscovery($this->tempDir . '/project', [$container]))->discover();

        self::assertSame(['alpha', 'mid', 'zeta'], array_map(static fn (Bundle $b): string => $b->name, $bundles));
    }

    public function testDiscoveringTwiceReportsTheSameOnce(): void
    {
        $root = $this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH;
        mkdir($root . '/broken/.claude-plugin', 0777, true);
        file_put_contents($root . '/broken/.claude-plugin/plugin.json', '{');
        $this->writeBundleRoot($root . '/ok', ['name' => 'ok']);

        $discovery = new BundleDiscovery($this->tempDir . '/project');
        $first = array_map(static fn (Bundle $b): string => $b->dir, $discovery->discover());
        $second = array_map(static fn (Bundle $b): string => $b->dir, $discovery->discover());

        self::assertSame($first, $second);
        self::assertCount(1, $discovery->warnings(), 'a re-discovery replaces rather than stacks its warnings');
    }

    public function testAMissingPluginPathWarnsInsteadOfThrowing(): void
    {
        $discovery = new BundleDiscovery($this->tempDir . '/project', [$this->tempDir . '/no-such-thing']);

        self::assertSame([], $discovery->discover());
        self::assertCount(1, $discovery->warnings());
        self::assertStringContainsString('no-such-thing', $discovery->warnings()[0]);
    }

    public function testHomeWithoutAnOwnerContributesNoUserTier(): void
    {
        $this->writeBundleRoot($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/ghost', ['name' => 'ghost']);
        // A HOME pointing at a bare relative is not an owned directory; the
        // user tier must fall silent rather than resolve through CWD.
        $this->useHomeSandbox('.', create: false);

        $bundles = (new BundleDiscovery($this->tempDir . '/project'))->discover();

        self::assertSame([], $bundles);
    }

    /**
     * One bundle per name, and the user tier is the copy that survives: a
     * project-tier duplicate is skipped with a warning naming it, never listed
     * beside its user-tier twin (ruling 2026-11-20).
     */
    public function testAUserTierCopyWinsADuplicateNameAndTheProjectCopyIsSkipped(): void
    {
        $project = $this->tempDir . '/project';
        $this->writeBundleRoot($project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin', ['name' => 'twin']);
        $this->writeBundleRoot($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin', ['name' => 'twin']);

        $discovery = new BundleDiscovery($project, [], ['twin']);
        $bundles = $discovery->discover();

        self::assertCount(1, $bundles, 'the duplicate trusted name is listed once');
        self::assertSame('user', $bundles[0]->tier, 'the user-tier copy is the one that loads');
        self::assertSame(
            realpath($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin'),
            $bundles[0]->dir,
        );
        $shadowed = array_values(array_filter(
            $discovery->warnings(),
            static fn (string $warning): bool => str_contains($warning, 'twin') && str_contains($warning, (string) realpath($project)),
        ));
        self::assertCount(1, $shadowed, 'the skipped project copy is named by its directory');
    }

    /**
     * The dedupe is not scoped to trusted names: the ruling says a user-tier and
     * a project-tier copy that share a name leave the user-tier copy as the one
     * that loads, trusted or not. The project copy is skipped with a warning,
     * and it is NOT recorded for the trust notice, because an untrusted name was
     * never refused for trust.
     */
    public function testAnUntrustedDuplicateNameKeepsOnlyTheUserCopy(): void
    {
        $project = $this->tempDir . '/project';
        $this->writeBundleRoot($project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin', ['name' => 'twin']);
        $this->writeBundleRoot($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin', ['name' => 'twin']);

        $discovery = new BundleDiscovery($project, [], ['some-other-bundle']);
        $bundles = $discovery->discover();

        self::assertCount(1, $bundles, 'an untrusted duplicate name is listed once');
        self::assertSame('user', $bundles[0]->tier, 'the user-tier copy is the one that loads');
        $shadowed = array_filter(
            $discovery->warnings(),
            static fn (string $warning): bool => str_contains($warning, 'twin') && str_contains($warning, (string) realpath($project)),
        );
        self::assertCount(1, $shadowed, 'the skipped project copy is named by its directory');
        self::assertSame([], $discovery->shadowedTrustedCopies(), 'an untrusted name draws no trust notice');
    }

    /**
     * The dedupe collapses project-tier copies of a trusted name and nothing
     * else: two user-tier copies of one trusted name are both the user's own
     * consent to that name, so both are discovered.
     */
    public function testTwoUserTierCopiesOfATrustedNameAreBothDiscovered(): void
    {
        $project = $this->tempDir . '/project';
        $this->writeBundleRoot($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin', ['name' => 'twin']);
        $elsewhere = $this->tempDir . '/elsewhere/twin';
        $this->writeBundleRoot($elsewhere, ['name' => 'twin']);

        $bundles = (new BundleDiscovery($project, [$elsewhere], ['twin']))->discover();

        self::assertCount(2, $bundles, 'two user-tier copies of one trusted name are not collapsed');
        self::assertSame(['user', 'user'], array_map(static fn (Bundle $bundle): string => $bundle->tier, $bundles));
    }

    /** A project-tier bundle with no user-tier twin is kept under its own tier. */
    public function testAProjectTierBundleWithoutAUserTwinIsKept(): void
    {
        $project = $this->tempDir . '/project';
        $this->writeBundleRoot($project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/solo', ['name' => 'solo']);

        $bundles = (new BundleDiscovery($project))->discover();

        self::assertCount(1, $bundles);
        self::assertSame('project', $bundles[0]->tier);
    }

    /**
     * Only channel, subscriber and hook content is refused for a project copy of
     * a trusted name; skills, commands and agents load regardless, so a bundle
     * carrying none of the trust-gated kinds reports no trust-gated content.
     */
    public function testOnlyChannelSubscriberAndHookContentIsTrustGated(): void
    {
        $skillsOnly = $this->tempDir . '/skills-only';
        $this->writeBundleRoot($skillsOnly, ['name' => 'skills-only']);
        mkdir($skillsOnly . '/skills/demo', 0777, true);
        file_put_contents($skillsOnly . '/skills/demo/SKILL.md', "demo\n");

        $skills = Bundle::fromDir($skillsOnly, 'project');
        self::assertNotNull($skills);
        self::assertFalse($skills->hasTrustGatedContent(), 'skills alone are never refused by trust');

        $withHooks = $this->tempDir . '/with-hooks';
        $this->writeBundleRoot($withHooks, ['name' => 'with-hooks']);
        mkdir($withHooks . '/hooks', 0777, true);
        file_put_contents($withHooks . '/hooks/hooks.json', '{"hooks":{}}');

        $hooked = Bundle::fromDir($withHooks, 'project');
        self::assertNotNull($hooked);
        self::assertTrue($hooked->hasTrustGatedContent(), 'a hooks/ directory is trust-gated');

        $emptyHooks = $this->tempDir . '/empty-hooks';
        $this->writeBundleRoot($emptyHooks, ['name' => 'empty-hooks']);
        mkdir($emptyHooks . '/hooks', 0777, true);
        file_put_contents($emptyHooks . '/hooks/README.md', "no hook files here\n");

        $noHookFile = Bundle::fromDir($emptyHooks, 'project');
        self::assertNotNull($noHookFile);
        self::assertFalse($noHookFile->hasTrustGatedContent(), 'a hooks/ directory with no hook file withholds nothing');

        $withChannel = $this->tempDir . '/with-channel';
        $this->writeBundleRoot($withChannel, ['name' => 'with-channel', 'entrypoints' => ['channel' => 'channel.php']]);
        file_put_contents($withChannel . '/channel.php', "<?php\n");

        $channel = Bundle::fromDir($withChannel, 'project');
        self::assertNotNull($channel);
        self::assertTrue($channel->hasTrustGatedContent(), 'a channel entrypoint is trust-gated');
    }

    /**
     * A project-tier copy shadowed by its user-tier twin never reaches discover()'s
     * list, but the trust notice still needs it: it is listed by
     * shadowedTrustedCopies(), so the refusal of its channel content is announced.
     */
    public function testAShadowedProjectCopyOfATrustedNameIsListedForTheTrustNotice(): void
    {
        $project = $this->tempDir . '/project';
        $projectCopy = $project . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin';
        $this->writeBundleRoot($projectCopy, ['name' => 'twin', 'entrypoints' => ['channel' => 'channel.php']]);
        file_put_contents($projectCopy . '/channel.php', "<?php\n");
        $this->writeBundleRoot($this->home . '/' . Bundle::INSTALLED_RELATIVE_PATH . '/twin', ['name' => 'twin']);

        $discovery = new BundleDiscovery($project, [], ['twin']);
        $bundles = $discovery->discover();
        $shadowed = $discovery->shadowedTrustedCopies();

        self::assertSame(['user'], array_map(static fn (Bundle $bundle): string => $bundle->tier, $bundles));
        self::assertCount(1, $shadowed, 'the shadowed project copy is recorded for the trust notice');
        self::assertSame('project', $shadowed[0]->tier);
        self::assertTrue($shadowed[0]->hasTrustGatedContent());

        $again = new BundleDiscovery($project, [], []);
        $again->discover();
        self::assertSame([], $again->shadowedTrustedCopies(), 'an untrusted name is shadowed without a trust notice, so nothing is recorded');
    }
}
