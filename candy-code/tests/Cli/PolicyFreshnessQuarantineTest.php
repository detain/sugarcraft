<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\TrustPolicyLedger;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Config\PolicySnapshot;
use SugarCraft\Code\Hooks\HookManager;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * rv-sec-3 (fix 8), behaviour side: the launch that FINDS a changed policy
 * must say so through the same channel `/notices` reads, and must not let
 * project hooks that nobody has seen run on that launch. The launch after —
 * with the change announced — honours them.
 *
 * Each "launch" is a statics reset plus one call to `Bootstrap::hooks()`
 * (which funnels through `policyQuarantineActive()` →
 * `ensurePolicyFreshnessChecked()` exactly as a real launch does). The file
 * shapes — user hooks.yaml, project hooks.yaml, trustedProjectHooks — are
 * the ones `BootstrapHookFileTest` already proves load through the real
 * loader, so what is under test here is only the freshness decision and the
 * entry filter.
 */
final class PolicyFreshnessQuarantineTest extends TestCase
{
    private string $tempDir = '';
    private string $home = '';
    private string $project = '';
    private string $originalHome = '';
    private mixed $originalServerHome = null;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/policy_freshness_' . uniqid('', true);
        $this->home = $this->tempDir . '/home';
        $this->project = $this->tempDir . '/project';
        mkdir($this->home . '/.candy-code', 0700, true);
        mkdir($this->project . '/.candy-code', 0700, true);

        $this->originalHome = getenv('HOME') ?: '';
        putenv('HOME=' . $this->home);
        $this->originalServerHome = $_SERVER['HOME'] ?? null;
        $_SERVER['HOME'] = $this->home;

        foreach (['CANDY_CODE_PROVIDER', 'CANDY_CODE_BACKEND_CMD', 'CANDY_CODE_MODEL', 'CANDY_CODE_PERMISSION_MODE'] as $var) {
            putenv($var);
        }

        $this->writeUserConfig(['trustedProjectHooks' => [$this->project]]);
        $this->resetFreshnessStatics();
    }

    protected function tearDown(): void
    {
        $this->resetFreshnessStatics();

        putenv('HOME=' . $this->originalHome);
        if ($this->originalServerHome === null) {
            unset($_SERVER['HOME']);
        } else {
            $_SERVER['HOME'] = $this->originalServerHome;
        }

        $this->removeTree($this->tempDir);
    }

    public function testTheFirstLaunchIsABaselineAndTheDriftedLaunchQuarantinesTheNewHookForOneLaunchOnly(): void
    {
        $this->writeUserHooks("hooks:\n  PreToolUse:\n    - name: from-home\n      command: 'true'\n");
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: old-guard\n      command: 'true'\n");

        // ---- launch 1: nothing has a history; every hook loads, no notice.
        $names1 = $this->launchHookChain();
        $this->assertContains('old-guard', $names1);
        $this->assertStringNotContainsString(
            'changed since the last launch',
            implode("\n", Bootstrap::launchNotices()),
            'a baseline launch must not cry policy drift at an untouched box'
        );
        $this->assertFileExists(PolicySnapshot::path(static fn (): string => self::configDir()));

        // ---- the operator edits both policy files between launches: the
        // user's own hook changes, AND the project gains a brand-new entry.
        $this->writeUserHooks("hooks:\n  PreToolUse:\n    - name: from-home\n      command: 'true'\n    - name: home-new\n      command: 'true'\n");
        $this->writeProjectHooks(
            "hooks:\n  PreToolUse:\n"
            . "    - name: old-guard\n      command: 'true'\n"
            . "    - name: repo-new\n      command: 'true'\n"
        );

        // ---- launch 2: loud notice, old entries honoured, the unseen one
        // quarantined — while the user's OWN new hook loads (consent there
        // is the notice).
        $this->resetFreshnessStatics();
        $before = \count(Bootstrap::launchNotices());
        $names2 = $this->launchHookChain();
        $notices = \array_slice(Bootstrap::launchNotices(), $before);

        $this->assertNotSame([], $notices);
        $this->assertStringContainsString(
            'changed since the last launch',
            implode("\n", $notices),
            'the drift notice must ride the launch-notice channel /notices reads'
        );
        $this->assertContains('old-guard', $names2, 'a project hook the last launch already ran is not the new thing');
        $this->assertContains('home-new', $names2, 'the user tier is never entry-quarantined — the operator owns that file');
        $this->assertNotContains('repo-new', $names2, 'the unseen project hook waits one launch');

        // ---- launch 3: the change has been seen and stated; it loads.
        $this->resetFreshnessStatics();
        $names3 = $this->launchHookChain();
        $this->assertContains('repo-new', $names3, 'quarantine is one launch, not a veto — permanence would brick legitimate edits');
    }

    /**
     * m19: a snapshot file that cannot be read is NOT a "no snapshot" — on a
     * tamper-evidence cache, corrupt bytes ARE the accusation. The launch must
     * take the drifted posture (announce + quarantine every project-hook
     * entry the launch cannot vouch for + heal the record), where the old
     * hand-rolled read silently skipped the tamper-compare for exactly one
     * launch — the window the review named. True absence stays quiet (the
     * day-one test above), which is what makes this refusal load-bearing.
     */
    public function testACorruptSnapshotAccusesInsteadOfSilentlyResettingTheBaseline(): void
    {
        $this->writeUserHooks("hooks:\n  PreToolUse:\n    - name: from-home\n      command: 'true'\n");
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: old-guard\n      command: 'true'\n");

        // ---- launch 1: baseline — the project hook is vouched for and the
        // snapshot exists.
        $names1 = $this->launchHookChain();
        $this->assertContains('old-guard', $names1);
        $snapshotPath = PolicySnapshot::path(static fn (): string => self::configDir());
        $this->assertFileExists($snapshotPath);

        // ---- someone (or something) tampers with the evidence between launches.
        $this->resetFreshnessStatics();
        file_put_contents($snapshotPath, '{not json');

        // ---- launch 2: the corrupt record must be treated as drift — loud
        // notice, and a hook this box used to run is quarantined until a
        // human sees it again.
        $before = \count(Bootstrap::launchNotices());
        $names2 = $this->launchHookChain();
        $notices = \array_slice(Bootstrap::launchNotices(), $before);

        $this->assertNotSame([], $notices);
        $this->assertStringContainsString(
            'changed since the last launch',
            implode("\n", $notices),
            'a corrupt tamper-evidence record must announce, never pass silently'
        );
        $this->assertNotContains('old-guard', $names2, 'the accusing launch cannot vouch for any project entry — all quarantine');

        // ---- the accusing launch also heals the record, so launch 3 sees the
        // entry as one it just stated and loads it: quarantine is still one
        // launch, not a permanent brick, and the corruption does not lurk.
        $this->resetFreshnessStatics();
        $names3 = $this->launchHookChain();
        $this->assertContains('old-guard', $names3, 'the healed record restores normal one-launch quarantine semantics');
        $this->assertFileExists($snapshotPath);
    }

    /**
     * C-EXT-1.b: the user's own `~/.claude/settings.json` joined the
     * fingerprint set. An edit to it between launches raises the same drift
     * notice a `config.json` or `hooks.yaml` edit raises — and the changed
     * row still loads on the drifted launch, because the user tier is never
     * entry-quarantined (the same consent law that lets `home-new` above
     * through on the drifted launch).
     */
    public function testAnEditToTheUserClaudeSettingsFileRaisesTheDriftNotice(): void
    {
        $settingsDir = $this->home . '/.claude';
        mkdir($settingsDir, 0700, true);
        file_put_contents(
            $settingsDir . '/settings.json',
            '{"hooks":{"PreToolUse":[{"matcher":"Bash","hooks":[{"type":"command","command":"./one.sh"}]}]}}'
        );

        $names1 = $this->launchHookChain();
        $this->assertContains('cc:user:PreToolUse:0', $names1);
        $this->assertStringNotContainsString(
            'changed since the last launch',
            implode("\n", Bootstrap::launchNotices()),
            'a baseline launch must not cry policy drift at an untouched box'
        );

        file_put_contents(
            $settingsDir . '/settings.json',
            '{"hooks":{"PreToolUse":[{"matcher":"Bash","hooks":[{"type":"command","command":"./two.sh"}]}]}}'
        );

        $this->resetFreshnessStatics();
        $names2 = $this->launchHookChain();
        $notices = implode("\n", Bootstrap::launchNotices());

        $this->assertStringContainsString(
            'changed since the last launch',
            $notices,
            'the user settings file is policy state now — editing it has to be announced'
        );
        $this->assertStringNotContainsString(
            'carries entries the last launch never saw',
            $notices,
            'a user-tier change is consent by authorship, never a project quarantine'
        );
        $this->assertContains('cc:user:PreToolUse:0', $names2, 'the changed user hook loads on the same launch that announces it');
    }

    public function testAnAbsentPriorSnapshotNeverQuarantines(): void
    {
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: day-one\n      command: 'true'\n");

        $names = $this->launchHookChain();

        $this->assertContains('day-one', $names, 'first launch after install has no baseline to be surprised by');
    }

    public function testAProjectOnlyDriftArmsTheQuarantineTheUserFilesCannotSee(): void
    {
        // ISS-090(a): the git-pull shape. Both user files sit untouched —
        // their fingerprints cannot arm anything — while the trusted repo's
        // hooks.yaml gains an entry nobody has seen. Before the fix the new
        // hook ran on the launch that first discovered it.
        $this->writeUserHooks("hooks:\n  PreToolUse:\n    - name: from-home\n      command: 'true'\n");
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: old-guard\n      command: 'true'\n");
        $this->launchHookChain();

        $this->writeProjectHooks(
            "hooks:\n  PreToolUse:\n"
            . "    - name: old-guard\n      command: 'true'\n"
            . "    - name: pulled-in\n      command: 'true'\n"
        );

        $this->resetFreshnessStatics();
        $before = \count(Bootstrap::launchNotices());
        $names = $this->launchHookChain();
        $notices = \array_slice(Bootstrap::launchNotices(), $before);

        $this->assertNotSame([], $notices, 'project-only drift must still speak through the launch-notice channel');
        $this->assertStringContainsString(
            'carries entries the last launch never saw',
            implode("\n", $notices),
            'the notice must name the file the operator reviews — the repo copy, not ~/.candy-code'
        );
        $this->assertContains('old-guard', $names, 'the seen entry is not the new thing');
        $this->assertNotContains('pulled-in', $names, 'the unseen entry waits one launch — the whole point');

        // And the next launch honours it: one-launch quarantine, not a veto.
        $this->resetFreshnessStatics();
        $this->assertContains('pulled-in', $this->launchHookChain());
    }

    public function testAnUnchangedSecondLaunchStaysSilentAboutProjectHooks(): void
    {
        // The negative half: identity comparison that re-arms on every launch
        // would quarantine (and announce) the same hook forever.
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: steady\n      command: 'true'\n");
        $this->launchHookChain();

        $this->resetFreshnessStatics();
        $before = \count(Bootstrap::launchNotices());
        $names = $this->launchHookChain();

        $this->assertSame([], \array_slice(Bootstrap::launchNotices(), $before), 'an untouched box must not cry drift');
        $this->assertContains('steady', $names);
    }

    public function testTheSnapshotRecordsTheEntryIdentitiesTheNextFilterNeeds(): void
    {
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: old-guard\n      command: 'true'\n");
        $this->launchHookChain();

        $record = PolicySnapshot::read(static fn (): string => self::configDir());

        $this->assertIsArray($record);
        $this->assertArrayHasKey(HostFs::slashed($this->project), HostFs::slashed($record['projectHooks']));
        $this->assertSame(
            ['old-guard|PreToolUse|true'],
            HostFs::slashed($record['projectHooks'])[HostFs::slashed($this->project)],
            'the identity triple the loader compares is name|event|command'
        );
    }

    /**
     * S-H10: the app's own config write (theme/model/settings editor) must not
     * make the next launch accuse the policy of changing under it.
     */
    public function testAnInAppConfigWriteDoesNotQuarantineTheNextLaunch(): void
    {
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: old-guard\n      command: 'true'\n");
        $this->launchHookChain();

        Bootstrap::writeUserConfig(['theme' => 'nord']);

        $this->resetFreshnessStatics();
        $names = $this->launchHookChain();
        $this->assertContains('old-guard', $names);
        $this->assertStringNotContainsString('changed since the last launch', implode("\n", Bootstrap::launchNotices()));
    }

    /** Regression guard on the guard: an external edit still quarantines, even after an in-app write. */
    public function testAnExternalConfigEditStillQuarantinesAfterAnInAppWrite(): void
    {
        $this->writeProjectHooks("hooks:\n  PreToolUse:\n    - name: old-guard\n      command: 'true'\n");
        $this->launchHookChain();

        // External edit lands first; the in-app write then merges on top of it.
        $this->writeUserConfig(['trustedProjectHooks' => [$this->project], 'sneaky' => true]);
        Bootstrap::writeUserConfig(['theme' => 'nord']);

        $this->resetFreshnessStatics();
        $this->launchHookChain();
        $this->assertStringContainsString('changed since the last launch', implode("\n", Bootstrap::launchNotices()));
    }

    // =========================================================================
    // Harness
    // =========================================================================

    /** One fake launch: fresh statics already reset; return PreToolUse names. */
    private function launchHookChain(): array
    {
        $hooks = (new \ReflectionMethod(Bootstrap::class, 'hooks'))->invoke(null, null, $this->project);
        $this->assertInstanceOf(HookManager::class, $hooks);

        $registry = (new \ReflectionProperty(HookManager::class, 'registry'));
        $registry->setAccessible(true);
        /** @var \SugarCraft\Code\Hooks\HookRegistry $reg */
        $reg = $registry->getValue($hooks);
        $getFor = new \ReflectionMethod($reg, 'getForEvent');
        $getFor->setAccessible(true);

        return array_map(
            static fn (object $hook): string => $hook->name(),
            $getFor->invoke($reg, 'PreToolUse')
        );
    }

    private static function configDir(): string
    {
        $method = new \ReflectionMethod(Bootstrap::class, 'trustedConfigDirPath');
        $method->setAccessible(true);

        return $method->invoke(null);
    }

    /**
     * A "new process" as far as the freshness guard is concerned: the
     * once-per-process flag, the decision, both quarantine inputs, the
     * per-path entries memo (its files change under a fixed name between
     * launches, which no real process ever does), and the notice store.
     */
    private function resetFreshnessStatics(): void
    {
        // W7-D: the freshness memo and entries caches moved to LaunchContext;
        // D22-L3: they ride the TrustPolicyLedger behind its one slot.
        foreach ([
            'policyFreshnessChecked' => false,
            'policyChanged' => false,
            'policyPreviousProjectHooks' => [],
            'policyPreviousTrustedRoots' => [],
            'hookFileEntries' => [],
        ] as $name => $value) {
            $property = new \ReflectionProperty(TrustPolicyLedger::class, $name);
            $property->setAccessible(true);
            $property->setValue(LaunchContext::trustPolicy(), $value);
        }
        LaunchNotices::reset();
    }

    private function writeUserConfig(array $config): void
    {
        file_put_contents($this->home . '/.candy-code/config.json', (string) json_encode($config));
    }

    private function writeUserHooks(string $yaml): void
    {
        file_put_contents($this->home . '/.candy-code/hooks.yaml', $yaml);
        clearstatcache();
    }

    private function writeProjectHooks(string $yaml): void
    {
        file_put_contents($this->project . '/.candy-code/hooks.yaml', $yaml);
        clearstatcache();
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            is_dir($path) ? @chmod($path, 0700) : null;
            is_dir($path) ? $this->removeTree($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
