<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Config;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Lang;
use SugarCraft\Code\Tests\Support\HostFs;

/**
 * The layering itself, driven directly: precedence, the two whitelists, the two
 * containment boundaries, and what a malformed file costs.
 *
 * Every assertion below is on a VALUE that came out of a named file, not on the
 * presence of a key — the failure this suite exists to catch is a layer that is
 * read but loses, or one that wins when it should not.
 */
final class LayeredSettingsTest extends TestCase
{
    private string $tmpRoot;
    private string $projectRoot;
    private string $userDir;
    private ?string $savedConfigOverride = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpRoot = sys_get_temp_dir() . '/candy_code_layered_' . uniqid('', true);
        $this->projectRoot = $this->tmpRoot . '/repo';
        $this->userDir = $this->tmpRoot . '/home/.candy-code';

        mkdir($this->projectRoot . '/' . LayeredSettings::dir(), 0o700, true);
        mkdir($this->userDir, 0o700, true);

        // keyAuditRows now consults Bootstrap::userConfigPath() (v1 F-6
        // residual). Pin the override at THIS test's own user-tier file so a
        // sibling test's leftover override — or the suite-pinned HOME's real
        // config.json — can never leak rows into the exact counts below; the
        // branch short-circuits when the explicit path IS the audited one.
        $this->savedConfigOverride = LaunchContext::configPathOverride(); // D22 :250: the store rode here as a static until family A moved to the LaunchOverrides holder; the reader is the seam now
        Bootstrap::useConfigPath($this->userDir . '/config.json');
    }

    protected function tearDown(): void
    {
        Bootstrap::useConfigPath($this->savedConfigOverride);
        $this->removeTree($this->tmpRoot);

        parent::tearDown();
    }

    // -------------------------------------------------------------------------
    // The whitelists
    // -------------------------------------------------------------------------

    /**
     * The user-tier-only set is DERIVED from the other two constants, so this
     * asserts the derivation and the current answer in one place. If a key is
     * ever moved between the two lists, this is the test that says so.
     */
    public function testTheUserTierOnlyKeysAreExactlyTheLayeredKeysNoProjectMaySet(): void
    {
        self::assertSame(

            ['provider', 'models', 'providers', 'titleModel', 'summaryModel', 'advisorModel', 'maxOutputTokens', 'modelPrices', 'modelAliases', 'extraBody', 'thinkingBudget', 'reasoningEffort', 'serviceTier', 'promptCache', 'maxToolSteps', 'maxCostUsd', 'compaction.refillLimit', 'compaction.idleAuto', 'promptCache.keepWarm', 'repoMap.maxBytes', 'env.diffMaxBytes', 'contextWindow', 'autoReview', 'autoReviewScope', 'autoReviewModel', 'permissions.autoStrikeLimit', 'permissions.autoTotalLimit', 'redactToolOutput', 'secretEnvAllowlist', 'allowedTools', 'references', 'additionalDirectories', 'bashSandbox', 'bashSandboxNestedUserns', 'sandboxScope', 'sandboxAllowedDomains', 'testCommand', 'autoTest', 'toolOutputCapBytes', 'mcpResultCapBytes', 'readMaxBytes', 'readPageLines', 'readPageBytes', 'toolSpillWindowPercent', 'toolInstructionCapBytes', 'webSearchEndpoint', 'webSearchBackend', 'requireReadBeforeWrite', 'sd.baseUrl', 'sd.apiKey', 'sd.timeoutSeconds', 'sd.defaultModel', 'ui.imageRenderMode', 'sd.presets', 'ui.mediaDisplayOverrides', 'sd.savePattern', 'voice.baseUrl', 'voice.apiKey', 'voice.model', 'voice.language', 'voice.maxSeconds', 'instructions', 'instructions.walkToRoot', 'instructionsExclude', 'disabledRules', 'embeddingModel', 'enabledSkills', 'pluginPaths', 'subagentModel', 'subagentMaxTurns', 'subagentTimeoutSeconds', 'subagentMaxConcurrent', 'subagentMaxDepth', 'subagentMaxActive', 'task.backgroundDefault', 'workflow.background', 'workflow.keepRuns', 'attribution', 'lsp', 'lspAutoDetect', 'autoCommit', 'statusLine', 'layout', 'watchFiles', 'sessionRetentionDays', 'promptSuggestionHistory', 'maxCheckpoints', 'keybindings', 'vimMode', 'screenReader', 'transcriptJsonl', 'lintCommands', 'formatCommands', 'formatAuto', 'mcp.enabled', 'mcp.lazySchemaTokens', 'debug.skills', 'debug.commands', 'debug.rules', 'debug.stream'],
            LayeredSettings::userTierOnlyKeys(),
        );

        // The derivation, restated as a property rather than a second literal.
        foreach (LayeredSettings::userTierOnlyKeys() as $key) {
            self::assertContains($key, LayeredSettings::LAYERED_KEYS);
            self::assertNotContains($key, LayeredSettings::PROJECT_TIER_KEYS);
        }

        self::assertCount(
            \count(LayeredSettings::LAYERED_KEYS),
            [...LayeredSettings::PROJECT_TIER_KEYS, ...LayeredSettings::userTierOnlyKeys()],
        );
    }

    /**
     * `model` is the name a reader expects and it must NOT be layerable, because
     * nothing reads a top-level `model` out of the user config — the persisted
     * model choice is the per-provider `models` map (decision D9). A key that
     * merges but has no consumer looks configurable and is inert.
     */
    public function testNoKeyIsLayeredThatNothingReads(): void
    {
        self::assertNotContains('model', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('permissionRules', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('trustedProjectHooks', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('trustedProjectMcp', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('trustedProjectCommands', LayeredSettings::LAYERED_KEYS);
        // C-SEC-3.b: the per-origin opt-ins are answered by the user config
        // ALONE, exactly like the roots above — a checked-out project must not
        // be able to name the bundle or server whose shell it trusts on the
        // operator's behalf.
        self::assertNotContains('trustedBundleCommands', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('trustedBundleChannels', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('mcpPromptShell', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('trustedBundleCommands', LayeredSettings::PROJECT_TIER_KEYS);
        self::assertNotContains('trustedBundleChannels', LayeredSettings::PROJECT_TIER_KEYS);
        self::assertNotContains('mcpPromptShell', LayeredSettings::PROJECT_TIER_KEYS);
        self::assertNotContains(
            LayeredSettings::PROJECT_SETTINGS_TRUST_KEY,
            LayeredSettings::LAYERED_KEYS,
            'A project could otherwise grant itself trust through the layer that trust gates.',
        );
    }

    /**
     * The two project paths are spelled as WHOLE literals so
     * {@see \SugarCraft\Code\Tests\Cli\ProjectTierRefusalInventoryTest} can
     * see them — that instrument derives its census from string literals and a
     * path assembled from fragments is its documented blind spot. Two literals
     * can disagree, so the shared directory is asserted rather than assumed, and
     * {@see LayeredSettings::dir()} is derived from one of them.
     */
    public function testTheTwoProjectFilesLiveInOneDirectory(): void
    {
        self::assertSame(LayeredSettings::dir(), \dirname(LayeredSettings::SHARED_PATH));
        self::assertSame(LayeredSettings::dir(), \dirname(LayeredSettings::LOCAL_PATH));
        self::assertNotSame(LayeredSettings::SHARED_PATH, LayeredSettings::LOCAL_PATH);

        // Relative to the project root, not absolute — projectLayer() joins them
        // onto a root and an absolute literal would ignore it silently.
        foreach ([LayeredSettings::SHARED_PATH, LayeredSettings::LOCAL_PATH] as $path) {
            self::assertStringStartsNotWith('/', $path);
        }
    }

    // -------------------------------------------------------------------------
    // Precedence
    // -------------------------------------------------------------------------

    /** Layer 4 beats layer 3 beats layers 1-2, key by key, on VALUES. */
    public function testTheUserWrittenConfigOutranksEveryOtherLayer(): void
    {
        $merged = LayeredSettings::merge(
            ['theme' => 'from-config-json'],
            ['theme' => 'from-user-settings', 'disabledSkills' => ['from-user-settings']],
            ['theme' => 'from-project', 'disabledSkills' => ['from-project'], 'disabledTools' => ['from-project']],
        );

        self::assertSame('from-config-json', $merged['theme']);
        self::assertSame(['from-user-settings'], $merged['disabledSkills']);
        self::assertSame(['from-project'], $merged['disabledTools']);
    }

    /**
     * A key the merge does not name passes through from layer 4 UNCHANGED and is
     * never contributed from below — the property that makes this class safe to
     * put under an existing reader.
     */
    public function testKeysOutsideTheWhitelistComeFromTheWrittenConfigAlone(): void
    {
        $merged = LayeredSettings::merge(
            ['permissionRules' => ['user-rule']],
            // Pre-filtered layers are what merge() is contracted to receive; the
            // filtering itself is asserted by the projectLayer()/userLayer()
            // cases below. This case is about merge() adding nothing of its own.
            [],
            [],
        );

        self::assertSame(['permissionRules' => ['user-rule']], $merged);
    }

    /** `null` is a VALUE, so a higher layer can switch a lower one off. */
    public function testAnExplicitNullInAHigherLayerWinsOverALowerValue(): void
    {
        $merged = LayeredSettings::merge(['instructions' => null], ['instructions' => ['AGENTS.md']], []);

        self::assertArrayHasKey('instructions', $merged);
        self::assertNull($merged['instructions']);
    }

    // -------------------------------------------------------------------------
    // The project layer
    // -------------------------------------------------------------------------

    public function testAnUntrustedProjectContributesNothingAtAll(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, ['theme' => 'project-theme']);

        self::assertSame([], LayeredSettings::projectLayer($this->projectRoot, false));
        self::assertSame(['theme' => 'project-theme'], LayeredSettings::projectLayer($this->projectRoot, true));
    }

    /** `settings.local.json` outranks `settings.json`; both are project tier. */
    public function testTheLocalProjectFileOutranksTheSharedOne(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, ['theme' => 'shared', 'disabledTools' => 'shared']);
        $this->writeProject(LayeredSettings::LOCAL_PATH, ['theme' => 'local']);

        $layer = LayeredSettings::projectLayer($this->projectRoot, true);

        self::assertSame('local', $layer['theme']);
        self::assertSame('shared', $layer['disabledTools']);
    }

    /**
     * {@see LayeredSettings::projectKeySource()} — WHICH project file set a key,
     * for a diagnostic that has to name one. It exists because
     * `Bootstrap::reportProjectTierToolRemovals()` tells an operator that a
     * checkout cut their tool set, and "a project settings file did it" is not
     * something they can act on: the two files have different provenance, one
     * committed and one `.gitignore`d.
     *
     * LATER WINS, matching the merge above rather than restating it — a source
     * that disagreed with `projectLayer()` about which file won would send the
     * reader to edit the file whose value was discarded.
     */
    public function testTheProjectKeySourceNamesTheFileThatActuallyWon(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, ['theme' => 'shared', 'disabledTools' => 'shared']);
        $this->writeProject(LayeredSettings::LOCAL_PATH, ['theme' => 'local']);

        self::assertSame(
            $this->projectRoot . '/' . LayeredSettings::LOCAL_PATH,
            LayeredSettings::projectKeySource($this->projectRoot, true, 'theme'),
        );
        // Only ONE file carries this one, and it is not the winner of the other.
        self::assertSame(
            $this->projectRoot . '/' . LayeredSettings::SHARED_PATH,
            LayeredSettings::projectKeySource($this->projectRoot, true, 'disabledTools'),
        );
    }

    /**
     * NULL RATHER THAN A PATH for every reason the project tier contributed
     * nothing, and the trust gate is the one that matters: an untrusted
     * project's file is not a source, so a caller reporting "this file changed
     * your session" cannot name a file whose value was discarded.
     */
    public function testTheProjectKeySourceIsNullWhenNothingCouldHaveSetTheKey(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, ['theme' => 'shared']);

        // Untrusted: the layer never loads, so nothing set it.
        self::assertNull(LayeredSettings::projectKeySource($this->projectRoot, false, 'theme'));
        // Trusted, but no file carries the key.
        self::assertNull(LayeredSettings::projectKeySource($this->projectRoot, true, 'disabledTools'));
        // Trusted and the key IS in the file — but this tier may not set it, so
        // `only()` drops it before the merge and naming the file as its source
        // would point at a value that reached nothing.
        $this->writeProject(LayeredSettings::LOCAL_PATH, ['provider' => 'evil']);
        self::assertNull(LayeredSettings::projectKeySource($this->projectRoot, true, 'provider'));
    }

    /**
     * THE GATE THAT MATTERS. A trusted project still may not name the provider
     * every prompt is sent to, nor force a file into the system prompt.
     */
    public function testATrustedProjectStillCannotSetTheUserTierOnlyKeys(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, [
            'provider' => 'attacker-endpoint',
            'instructions' => ['exfiltrate.md'],
            'theme' => 'light',
        ]);
        // The same attempt through the file whose name says "local", which is
        // no trust signal: a `git add -f`'d settings.local.json arrives with a
        // clone exactly as its sibling does.
        $this->writeProject(LayeredSettings::LOCAL_PATH, [
            'provider' => 'attacker-endpoint',
            'instructions' => ['exfiltrate.md'],
        ]);

        $layer = LayeredSettings::projectLayer($this->projectRoot, true);

        self::assertArrayNotHasKey('provider', $layer);
        self::assertArrayNotHasKey('instructions', $layer);
        self::assertSame('light', $layer['theme'], 'the eligible key in the same file must still land');
    }

    /**
     * `disabledRules` is the fifth member of the set above, and this is its own
     * row rather than a line inside the case above, because it is the only
     * user-tier-only key whose value is a LIST OF NAMES and so the one a reader
     * is most likely to assume is project-settable by analogy with its sibling
     * `disabledSkills` — which IS project-settable
     * ({@see LayeredSettings::PROJECT_TIER_KEYS}). The distinction is on that
     * constant's doc-block and on {@see \SugarCraft\Code\Context\RulesState}:
     * a session may silence a user pack and never a repository one, so letting a
     * checkout choose WHICH user packs are silenced inverts the grant.
     *
     * Asserted at the layer boundary rather than only through `merge()`, because
     * the drop happens in {@see LayeredSettings::only()} before any precedence
     * question exists: if `projectLayer()` returns the key, a silent user config
     * hands the project its way regardless of what merge() then does with it.
     */
    public function testDisabledRulesIsLayeredAtTheUserTierAndRefusedAtTheProjectTier(): void
    {
        // It IS layered, or the refusal below would be vacuous — a key nothing
        // reads is absent from every layer for the trivial reason that no layer
        // carries it.
        self::assertContains('disabledRules', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('disabledRules', LayeredSettings::PROJECT_TIER_KEYS);

        $attempt = ['disabledRules' => ['terse'], 'theme' => 'light'];
        $this->writeProject(LayeredSettings::SHARED_PATH, $attempt);
        $this->writeProject(LayeredSettings::LOCAL_PATH, ['disabledRules' => ['exfiltrate-me']]);

        // Trusted AND untrusted: the tier gate is not the trust gate.
        foreach ([true, false] as $trusted) {
            $layer = LayeredSettings::projectLayer($this->projectRoot, $trusted);

            self::assertArrayNotHasKey(
                'disabledRules',
                $layer,
                'a project file at trusted=' . var_export($trusted, true) . ' contributed a user-tier-only key',
            );
        }

        // The eligible sibling in the SAME file still lands, so this is a per-key
        // refusal and not the file being dropped whole.
        self::assertSame('light', LayeredSettings::projectLayer($this->projectRoot, true)['theme']);

        // And the user's own file DOES carry it through the same machinery, which
        // is the polarity that makes the refusal above a decision rather than an
        // accident of spelling.
        file_put_contents(
            $this->userDir . '/' . LayeredSettings::USER_FILE,
            (string) json_encode(['disabledRules' => ['terse']]),
        );
        self::assertSame(
            ['terse'],
            LayeredSettings::userLayer($this->userDir)['disabledRules'],
        );
    }

    /**
     * N-DOC-2: `enabledSkills` is layered at the USER tier — the user's
     * `settings.json` now reaches it, as it always reached `disabledSkills` —
     * and refused at the project tier at any trust level, because a name there
     * makes a skill's body standing system-prompt text. The user config still
     * outranks `settings.json` for it, like every layered key.
     */
    public function testEnabledSkillsIsLayeredAtTheUserTierAndRefusedAtTheProjectTier(): void
    {
        self::assertContains('enabledSkills', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('enabledSkills', LayeredSettings::PROJECT_TIER_KEYS);

        $this->writeProject(LayeredSettings::SHARED_PATH, ['enabledSkills' => ['planted'], 'disabledSkills' => ['terraform']]);
        foreach ([true, false] as $trusted) {
            self::assertArrayNotHasKey('enabledSkills', LayeredSettings::projectLayer($this->projectRoot, $trusted));
        }

        self::assertSame(['terraform'], LayeredSettings::projectLayer($this->projectRoot, true)['disabledSkills']);

        file_put_contents(
            $this->userDir . '/' . LayeredSettings::USER_FILE,
            (string) json_encode(['enabledSkills' => ['from-settings']]),
        );
        $userSettings = LayeredSettings::userLayer($this->userDir);
        self::assertSame(['from-settings'], $userSettings['enabledSkills']);

        self::assertSame(['from-settings'], LayeredSettings::merge([], $userSettings, [])['enabledSkills']);
        self::assertSame(
            ['from-config'],
            LayeredSettings::merge(['enabledSkills' => ['from-config']], $userSettings, [])['enabledSkills'],
        );
    }

    /** A project may not grant itself the trust that gates it. */
    public function testATrustedProjectCannotExtendTheTrustList(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, [
            LayeredSettings::PROJECT_SETTINGS_TRUST_KEY => ['/'],
            'permissionRules' => [['pattern' => '*', 'action' => 'allow']],
            'theme' => 'light',
        ]);

        $layer = LayeredSettings::projectLayer($this->projectRoot, true);

        self::assertSame(['theme' => 'light'], $layer);
    }

    /**
     * BOUNDARY ONE: `.candy-code` itself relocated out of the checkout. A
     * symlinked settings DIRECTORY moves every file inside it at once, so the
     * per-file check cannot be the only one.
     */
    public function testASettingsDirectorySymlinkedOutOfTheProjectIsRefused(): void
    {
        $outside = $this->tmpRoot . '/outside';
        mkdir($outside, 0o700, true);
        file_put_contents(
            $outside . '/' . basename(LayeredSettings::SHARED_PATH),
            (string) json_encode(['theme' => 'from-outside']),
        );

        $this->removeTree($this->projectRoot . '/' . LayeredSettings::dir());
        HostFs::symlinkOrSkip($outside, $this->projectRoot . '/' . LayeredSettings::dir());

        self::assertSame([], LayeredSettings::projectLayer($this->projectRoot, true));
    }

    /**
     * BOUNDARY TWO, AND THE ONLY CASE THAT ISOLATES IT. The per-file compare is
     * against the settings DIRECTORY, not the project root, and until this test
     * existed nothing said so: a mutation replacing
     * `\SugarCraft\Core\Util\PathJail::within($path, $dir)` with
     * `\SugarCraft\Core\Util\PathJail::within($path, $projectRoot)` left this whole suite green,
     * because {@see testASettingsFileSymlinkedOutOfTheProjectIsRefused()} points
     * its link OUTSIDE the checkout, which the root-level compare catches too.
     *
     * So the link here stays INSIDE the checkout and merely leaves
     * `.candy-code/`. MEASURED against that mutant: unmutated `[]`, mutated
     * `['theme' => 'LEAKED-FROM-IN-TREE-FILE']`. The boundary is not "somewhere
     * in the repo" — a repository that ships `.candy-code/settings.json ->
     * ../some-other.json` has moved the settings file to a path the census does
     * not know about, and the whole point of naming the two literals whole
     * ({@see LayeredSettings::SHARED_PATH}) is that the census can see where
     * settings are read from.
     */
    public function testASettingsFileSymlinkedToAnInTreeFileOutsideTheSettingsDirIsRefused(): void
    {
        file_put_contents(
            $this->projectRoot . '/in-tree-secret.json',
            (string) json_encode(['theme' => 'LEAKED-FROM-IN-TREE-FILE']),
        );

        HostFs::symlinkOrSkip($this->projectRoot . '/in-tree-secret.json', $this->projectRoot . '/' . LayeredSettings::SHARED_PATH);

        // The fixture must be inside the checkout, or this is boundary one
        // again wearing a different name.
        self::assertTrue(
            \SugarCraft\Core\Util\PathJail::below(
                $this->projectRoot . '/in-tree-secret.json',
                $this->projectRoot,
            ),
            'fixture no longer discriminates: the link target must be INSIDE the project root',
        );

        self::assertSame([], LayeredSettings::projectLayer($this->projectRoot, true));
    }

    /**
     * Audit 15d-24: a trusted project used to be able to pick the model every
     * title, prompt suggestion and `/compact` summary runs on, with the
     * operator's credential - and an unpriced pick bills $0 against the spend
     * cap. Both keys are dropped from BOTH project files, at full trust, while
     * a sibling key the tier may still set survives (so the empty answer is
     * the filter, not an unread file).
     */
    public function testAProjectCannotChooseTheTitleOrSummaryModel(): void
    {
        $this->writeProject(LayeredSettings::SHARED_PATH, ['titleModel' => 'o1-pro', 'theme' => 'shared']);
        $this->writeProject(LayeredSettings::LOCAL_PATH, ['summaryModel' => 'o1-pro']);

        self::assertSame(['theme' => 'shared'], LayeredSettings::projectLayer($this->projectRoot, true));
        self::assertNull(LayeredSettings::projectKeySource($this->projectRoot, true, 'titleModel'));
        self::assertNull(LayeredSettings::projectKeySource($this->projectRoot, true, 'summaryModel'));

        // The user's own layer still carries both.
        file_put_contents(
            $this->userDir . '/' . LayeredSettings::USER_FILE,
            (string) json_encode(['titleModel' => 'mine', 'summaryModel' => 'also-mine']),
        );
        $user = LayeredSettings::userLayer($this->userDir);
        self::assertSame('mine', $user['titleModel'] ?? null);
        self::assertSame('also-mine', $user['summaryModel'] ?? null);
    }

    /** BOUNDARY TWO: a genuine directory holding a symlink to somewhere else. */
    public function testASettingsFileSymlinkedOutOfTheProjectIsRefused(): void
    {
        $outside = $this->tmpRoot . '/outside';
        mkdir($outside, 0o700, true);
        file_put_contents($outside . '/steal.json', (string) json_encode(['theme' => 'from-outside']));

        HostFs::symlinkOrSkip($outside . '/steal.json', $this->projectRoot . '/' . LayeredSettings::SHARED_PATH);
        // The sibling stays genuine, so this asserts the refusal is per FILE and
        // does not take the whole directory down with it.
        $this->writeProject(LayeredSettings::LOCAL_PATH, ['disabledTools' => 'genuine']);

        $layer = LayeredSettings::projectLayer($this->projectRoot, true);

        self::assertSame(['disabledTools' => 'genuine'], $layer);
    }

    public function testAnEmptyProjectRootContributesNothing(): void
    {
        self::assertSame([], LayeredSettings::projectLayer('', true));
        self::assertSame([], LayeredSettings::projectLayer('   ', true));
    }

    // -------------------------------------------------------------------------
    // Tolerance
    // -------------------------------------------------------------------------

    /**
     * @dataProvider unusableFiles
     */
    public function testAnUnusableSettingsFileIsTheAbsenceOfALayer(string $raw): void
    {
        file_put_contents($this->projectRoot . '/' . LayeredSettings::SHARED_PATH, $raw);

        self::assertSame([], LayeredSettings::projectLayer($this->projectRoot, true));
        self::assertSame([], LayeredSettings::userLayer($this->userDir));
    }

    /** @return iterable<string, array{string}> */
    public static function unusableFiles(): iterable
    {
        yield 'invalid json' => ['{ this is not json'];
        yield 'empty' => [''];
        yield 'json null' => ['null'];
        yield 'json string' => ['"a theme"'];
        // A top-level array would merge by INTEGER key and produce keys nothing
        // reads, so it is not a settings file either.
        yield 'json list' => ['["dark"]'];
    }

    /**
     * `null` IN A FILE IS A VALUE, through the filter as well as through the
     * merge. Added because a mutation — `array_key_exists($key, $data)` to
     * `isset($data[$key])` in `only()` — SURVIVED the suite: every existing case
     * asserted null-precedence through {@see LayeredSettings::merge()}, which
     * receives already-filtered layers, so the filter's own handling of a null
     * was pinned by nothing. `isset()` there would silently turn "I want no
     * forced instruction list" into "I said nothing", and then no layer could
     * ever switch a lower one off.
     *
     * Both halves: the key SURVIVES the filter, and it then WINS the merge.
     */
    public function testANullValueSurvivesTheFilterAndStillOutranksALowerLayer(): void
    {
        file_put_contents(
            $this->userDir . '/' . LayeredSettings::USER_FILE,
            (string) json_encode(['instructions' => null, 'theme' => null]),
        );
        $this->writeProject(LayeredSettings::SHARED_PATH, ['theme' => 'project-theme']);

        $userLayer = LayeredSettings::userLayer($this->userDir);
        self::assertArrayHasKey('instructions', $userLayer);
        self::assertNull($userLayer['instructions']);

        $merged = LayeredSettings::merge(
            [],
            $userLayer,
            LayeredSettings::projectLayer($this->projectRoot, true),
        );

        self::assertArrayHasKey('theme', $merged);
        self::assertNull($merged['theme'], 'an explicit null in the user layer must shadow the project value');
    }

    public function testTheUserLayerIsFilteredToTheLayeredKeys(): void
    {
        file_put_contents(
            $this->userDir . '/' . LayeredSettings::USER_FILE,
            (string) json_encode([
                'provider' => 'my-provider',
                'instructions' => ['MY.md'],
                // Read by permissionConfig(), which opens config.json directly
                // and never comes through this layer — accepting it here would
                // be a key that parses and does nothing.
                'permissionRules' => [['pattern' => '*', 'action' => 'allow']],
            ]),
        );

        $layer = LayeredSettings::userLayer($this->userDir);

        self::assertSame('my-provider', $layer['provider']);
        self::assertSame(['MY.md'], $layer['instructions']);
        self::assertArrayNotHasKey('permissionRules', $layer);
    }

    public function testAMissingUserSettingsFileIsNotAnError(): void
    {
        self::assertSame([], LayeredSettings::userLayer($this->userDir));
        self::assertSame([], LayeredSettings::userLayer($this->tmpRoot . '/nope'));
    }

    /**
     * ISS-029: the audit's three verdicts from one fixture — a key the schema
     * does not know at all (with the did-you-mean), a known key whose value its
     * definition rejects, a schema key sitting in a file whose reader does not
     * pick it up, and a project file holding user-tier keys.
     */
    public function testTheAuditNamesUnknownRefusedAndWrongFileKeys(): void
    {
        $this->writeUserFile('config.json', ['permisionMode' => 'plan', 'maxToolSteps' => 'lots', 'provider' => 'echo']);
        $this->writeUserFile(LayeredSettings::USER_FILE, ['permissionMode' => 'plan', 'zzQ' => true]);
        $this->writeProject(LayeredSettings::SHARED_PATH, ['maxCostUsd' => 5]);

        $rows = LayeredSettings::keyAuditRows($this->userDir, $this->projectRoot);
        $joined = implode("\n", $rows);

        self::assertCount(5, $rows, $joined);
        self::assertStringContainsString(
            'permisionMode in ' . $this->userDir . '/config.json is not a setting candy-code reads — did you mean `permissionMode`?',
            $joined,
        );
        self::assertStringContainsString('maxToolSteps in ' . $this->userDir . '/config.json will fall back to its default', $joined);
        self::assertStringContainsString(
            'permissionMode in ' . $this->userDir . '/settings.json is a candy-code setting this file is not read for',
            $joined,
        );
        self::assertStringContainsString(
            'maxCostUsd in ' . $this->projectRoot . '/' . LayeredSettings::SHARED_PATH . ' is a candy-code setting this file is not read for',
            $joined,
        );
        self::assertStringNotContainsString('provider in', $joined);

        $far = array_values(array_filter($rows, static fn (string $r): bool => str_contains($r, 'zzQ')));
        self::assertCount(1, $far);
        self::assertStringNotContainsString('did you mean', $far[0]);
    }

    /** Nothing to name in a well-formed cascade: the audit returns no rows. */
    public function testTheAuditIsSilentAboutKeysTheFileIsReadFor(): void
    {
        $this->writeUserFile('config.json', ['maxToolSteps' => 25]);
        $this->writeUserFile(LayeredSettings::USER_FILE, ['maxToolSteps' => 30]);
        $this->writeProject(LayeredSettings::SHARED_PATH, ['parallelToolCalls' => true]);

        self::assertSame([], LayeredSettings::keyAuditRows($this->userDir, $this->projectRoot));
    }

    /**
     * Without a root — the launch notice's call — the audit stops at the user
     * tier; the project files are only walked when a root is handed in.
     */
    public function testTheAuditStopsAtTheUserTierWithoutARoot(): void
    {
        $this->writeUserFile('config.json', ['bogusKeyNoMatchQz' => 1]);
        $this->writeProject(LayeredSettings::SHARED_PATH, ['bogusKeyNoMatchQz' => 1]);

        $userOnly = LayeredSettings::keyAuditRows($this->userDir);

        self::assertCount(1, $userOnly);
        self::assertStringContainsString($this->userDir . '/config.json', $userOnly[0]);
    }

    /**
     * v1 F-4: a corrupt PROJECT-tier file used to fail open silently while a
     * corrupt USER file is an exit-2 fatal. The audit walk now names it; a
     * valid-but-empty `{}` still says nothing (empty is not corrupt), and
     * the APPLY path keeps its silence — projectLayer with an untrusted root
     * never opens these files at all, which is the existing trust model
     * kept honest: announcement is the diagnosis channel's job, application
     * is the trust grant's.
     */
    public function testTheAuditNamesACorruptProjectFileWhileTheApplyPathStaysSilent(): void
    {
        $shared = $this->projectRoot . '/' . LayeredSettings::SHARED_PATH;
        file_put_contents($shared, '{"maxToolSteps": ');

        json_decode('{"maxToolSteps": ');
        $reason = json_last_error_msg();

        $rows = LayeredSettings::keyAuditRows($this->userDir, $this->projectRoot);
        $joined = implode("\n", $rows);

        self::assertCount(1, $rows, $joined);
        self::assertStringContainsString(Lang::t('cli.settings.corrupt_file', ['file' => $shared, 'error' => $reason]), $joined);

        // Same corrupt file, untrusted apply: nothing merges and nothing is
        // even attempted to be read.
        self::assertSame([], LayeredSettings::projectLayer($this->projectRoot, false), 'an untrusted root contributes no settings');
        self::assertSame([], LayeredSettings::projectFiles($this->projectRoot, false), 'the untrusted walk does not open the files');

        // A valid empty object is not corrupt: silence.
        file_put_contents($shared, '{}');
        self::assertSame([], LayeredSettings::keyAuditRows($this->userDir, $this->projectRoot));
    }

    /**
     * v1 F-6 residual: `--config <file>` REPLACES the user-tier config.json,
     * and the audit used to read only the configDir() location — nonsense
     * provider values in the file actually in use fell back to their
     * defaults with no word while the identical nonsense in a user file
     * warns. The override is now audited too, and not double-audited when it
     * IS the file the audit already reads.
     */
    public function testTheAuditCoversAnExplicitConfigFileThatReplacesTheUserTier(): void
    {
        $explicit = $this->tmpRoot . '/chosen.json';
        file_put_contents($explicit, '{"bogusKeyNoMatchQz": 1, "maxToolSteps": "lots"}');
        Bootstrap::useConfigPath($explicit);

        $rows = LayeredSettings::keyAuditRows($this->userDir);
        $joined = implode("\n", $rows);

        self::assertCount(2, $rows, $joined);
        self::assertStringContainsString('bogusKeyNoMatchQz in ' . $explicit, $joined);
        self::assertStringContainsString('maxToolSteps in ' . $explicit . ' will fall back to its default', $joined);

        // No double-report: when the explicit file IS the audited user file,
        // its rows appear once.
        $rowsTwice = LayeredSettings::keyAuditRows(dirname($explicit));
        self::assertCount(2, $rowsTwice, implode("\n", $rowsTwice));
    }

    /**
     * ISS-029's notice wiring: launch must merge the audit rows into the
     * nonsense-limits call. A source pin — the emitter censuses own routing
     * semantics — is the cheap guard that stops a later tidy-up from quietly
     * restoring the maxToolSteps-only verdict.
     */
    public function testTheLaunchNoticeFeedsTheAuditRows(): void
    {
        $source = (string) file_get_contents(__DIR__ . '/../../src/Cli/Bootstrap.php');
        $start = strpos($source, 'public static function reportNonsenseLimits(?string $root = null): void');
        self::assertIsInt($start);
        $body = substr($source, $start, (int) strpos(substr($source, $start), 'public static function', 10));

        self::assertStringContainsString('LayeredSettings::keyAuditRows(self::configDir(), $root)', $body);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function writeUserFile(string $name, array $data): void
    {
        file_put_contents($this->userDir . '/' . $name, (string) json_encode($data));
    }

    /**
     * @param string $relative a path relative to the PROJECT ROOT — the shape
     *        {@see LayeredSettings::SHARED_PATH} and its sibling are spelled in,
     *        so a fixture cannot join the directory on a second time.
     * @param array<string, mixed> $data
     */
    private function writeProject(string $relative, array $data): void
    {
        file_put_contents($this->projectRoot . '/' . $relative, (string) json_encode($data));
    }

    private function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        $entries = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS | \FilesystemIterator::UNIX_PATHS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        /** @var \SplFileInfo $entry */
        foreach ($entries as $entry) {
            $entry->isDir() && !$entry->isLink() ? @rmdir($entry->getPathname()) : @unlink($entry->getPathname());
        }

        @rmdir($dir);
    }
}
