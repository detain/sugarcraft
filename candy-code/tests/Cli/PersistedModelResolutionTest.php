<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Cli;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Agents\ModelAliases;
use SugarCraft\Code\Cli\LaunchContext;
use SugarCraft\Code\Cli\LaunchNotices;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Config\Settings\SettingSource;
use SugarCraft\Code\Config\Settings\SettingsSchema;
use SugarCraft\Code\Tui\Settings\SettingsSources;
use SugarCraft\Code\Tests\Support\BackendSelectionEnvSandboxTrait;

/**
 * Decision D9: the model choice persists as `models: {"<provider>": "<model>"}`
 * on the user tier, and resolves `--model` > `$CANDY_CODE_MODEL` > the entry for
 * THIS provider > the provider default — at BOTH readers that share
 * `Bootstrap::selectedModelName()`, so the status-bar caption cannot name a
 * different model than the backend runs.
 */
final class PersistedModelResolutionTest extends TestCase
{
    use BackendSelectionEnvSandboxTrait;

    private string $tempDir;
    private string $originalHome;
    private mixed $originalServerHome;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempDir = sys_get_temp_dir() . '/persisted_model_' . uniqid('', true);
        mkdir($this->tempDir . '/home/.candy-code', 0700, true);

        $this->originalHome = getenv('HOME') ?: '';
        putenv('HOME=' . $this->tempDir . '/home');
        $this->originalServerHome = $_SERVER['HOME'] ?? null;
        $_SERVER['HOME'] = $this->tempDir . '/home';

        $this->clearBackendSelectionEnv();
        Bootstrap::useModel(null);
        Bootstrap::usePermissionMode(null);
        Bootstrap::useConfigPath(null);
    }

    protected function tearDown(): void
    {
        Bootstrap::useModel(null);
        Bootstrap::usePermissionMode(null);
        Bootstrap::useConfigPath(null);

        if ($this->originalHome !== '') {
            putenv('HOME=' . $this->originalHome);
        } else {
            putenv('HOME');
        }

        if ($this->originalServerHome === null) {
            unset($_SERVER['HOME']);
        } else {
            $_SERVER['HOME'] = $this->originalServerHome;
        }

        $this->restoreBackendSelectionEnv();
        $this->removeDirectory($this->tempDir);

        parent::tearDown();
    }

    public function testThePersistedModelForTheSelectedProviderIsTheCaption(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted', 'sglang' => 'other-provider-model']]);
        putenv('CANDY_CODE_PROVIDER=openai');

        self::assertSame(['openai', 'gpt-persisted'], Bootstrap::selectedProviderLabel());
    }

    public function testThePersistedModelIsTheModelTheBackendActuallyUses(): void
    {
        $this->writeConfig(['models' => ['sglang' => 'persisted-for-sglang']]);

        $backend = Bootstrap::backendFor('sglang');

        self::assertSame('persisted-for-sglang', (new \ReflectionProperty($backend, 'model'))->getValue($backend));
    }

    /** Keyed by provider: another provider's entry never reaches this one. */
    public function testAnotherProvidersEntryIsNotUsed(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);

        $backend = Bootstrap::backendFor('sglang');

        self::assertNotSame('gpt-persisted', (new \ReflectionProperty($backend, 'model'))->getValue($backend));
    }

    public function testTheEnvironmentVariableOutranksThePersistedModel(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);
        putenv('CANDY_CODE_PROVIDER=openai');
        putenv('CANDY_CODE_MODEL=from-the-environment');

        self::assertSame('from-the-environment', Bootstrap::selectedProviderLabel()[1]);
    }

    /** The flag can speak a name; the alias map says what it dials. */
    public function testTheFlagNameIsDialedThroughTheAliasMap(): void
    {
        $this->writeConfig([
            'modelAliases' => ['cheap' => 'served/real'],
            'models' => ['openai' => 'gpt-persisted'],
        ]);
        putenv('CANDY_CODE_PROVIDER=openai');
        Bootstrap::useModel('cheap');

        self::assertSame('served/real', Bootstrap::selectedProviderLabel()[1], 'the alias target is what launches');
        self::assertSame('served/real', LaunchContext::selectedModelName('openai'));
    }

    /** An inherit target is no choice: the next link in the chain answers. */
    public function testAnInheritAliasOnTheFlagFallsToThePersistedModel(): void
    {
        $this->writeConfig([
            'modelAliases' => ['cheap' => 'inherit'],
            'models' => ['openai' => 'gpt-persisted'],
        ]);
        putenv('CANDY_CODE_PROVIDER=openai');
        Bootstrap::useModel('cheap');

        self::assertSame('gpt-persisted', Bootstrap::selectedProviderLabel()[1]);
    }

    /**
     * An unmapped tier name on the flag, the variable or the persisted row is
     * served by no provider: it falls to the next link, with one launch
     * notice naming where it came from.
     */
    public function testAnUnmappedTierNameFallsToTheNextLinkWithANotice(): void
    {
        LaunchNotices::reset();
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted', 'sglang' => 'Sonnet']]);
        putenv('CANDY_CODE_PROVIDER=openai');
        Bootstrap::useModel('opus');

        self::assertSame('gpt-persisted', LaunchContext::selectedModelName('openai'), 'the flag\'s tier name falls to the persisted model');
        Bootstrap::useModel(null);
        putenv('CANDY_CODE_MODEL=haiku');
        self::assertSame('gpt-persisted', LaunchContext::selectedModelName('openai'), 'so does the variable\'s');
        putenv('CANDY_CODE_MODEL=');
        self::assertNull(LaunchContext::selectedModelName('sglang'), 'a persisted tier name leaves the provider default');

        $aliases = ModelAliases::none();
        self::assertSame([
            $aliases->tierNotice('opus', '--model'),
            $aliases->tierNotice('haiku', '$CANDY_CODE_MODEL'),
            $aliases->tierNotice('Sonnet', 'models.sglang'),
        ], Bootstrap::launchNotices());
        LaunchNotices::reset();
    }

    /** A legacy persisted row stored the spoke name; the launch resolves it the same way. */
    public function testAPersistedAliasNameIsDialedThroughTheMapToo(): void
    {
        $this->writeConfig([
            'modelAliases' => ['cheap' => 'sg/actual'],
            'models' => ['sglang' => 'cheap'],
        ]);

        self::assertSame('sg/actual', LaunchContext::selectedModelName('sglang'));
        $backend = Bootstrap::backendFor('sglang');

        self::assertSame('sg/actual', (new \ReflectionProperty($backend, 'model'))->getValue($backend));
    }

    /** A persisted name mapped to inherit pins nothing: the provider default answers. */
    public function testAPersistedInheritAliasLeavesTheProviderDefault(): void
    {
        $this->writeConfig([
            'modelAliases' => ['cheap' => 'inherit'],
            'models' => ['sglang' => 'cheap'],
        ]);

        self::assertNull(LaunchContext::selectedModelName('sglang'), 'inherit is not a pinned model');
    }

    /** The title/summary backend dials a spoken name through the same map. */
    public function testTheToollessBackendDialsThroughTheAliasMap(): void
    {
        $this->writeConfig(['modelAliases' => ['cheap' => 't/real']]);
        putenv('CANDY_CODE_PROVIDER=sglang');
        putenv('CANDY_CODE_TITLE_MODEL=cheap');

        $method = new \ReflectionMethod(Bootstrap::class, 'toollessBackend');
        $method->setAccessible(true);
        $backend = $method->invoke(null, 'CANDY_CODE_TITLE_MODEL', 'titleModel', 'caller-default');

        self::assertNotNull($backend);
        self::assertSame('t/real', (new \ReflectionProperty($backend, 'model'))->getValue($backend), 'the mapped name is what the title call dials');

        $this->writeConfig(['modelAliases' => ['cheap' => 'inherit']]);
        $inherit = $method->invoke(null, 'CANDY_CODE_TITLE_MODEL', 'titleModel', 'caller-default');

        self::assertNotNull($inherit, 'inherit still leaves a backend, on the caller default');
        self::assertSame('caller-default', (new \ReflectionProperty($inherit, 'model'))->getValue($inherit));

        // A tier name nothing maps is no choice either: no provider serves it.
        putenv('CANDY_CODE_TITLE_MODEL=haiku');
        $this->writeConfig([]);
        $tier = $method->invoke(null, 'CANDY_CODE_TITLE_MODEL', 'titleModel', 'caller-default');
        self::assertNotNull($tier);
        self::assertSame('caller-default', (new \ReflectionProperty($tier, 'model'))->getValue($tier));
        putenv('CANDY_CODE_TITLE_MODEL=');
    }

    /**
     * The summary model the engine carries for the in-turn step summary and
     * compaction is dialed through the same map: a mapped name is its target,
     * and an unmapped tier name is no summary model at all, so the turn's own
     * model summarizes, with a launch notice.
     */
    public function testTheSummaryModelIsDialedThroughTheAliasMap(): void
    {
        LaunchNotices::reset();
        $saved = getenv('CANDY_CODE_SUMMARY_MODEL');
        try {
            putenv('CANDY_CODE_SUMMARY_MODEL');
            $this->writeConfig(['modelAliases' => ['opus' => 'served/opus'], 'summaryModel' => 'haiku']);
            self::assertNull(LaunchContext::summaryModel(), 'an unmapped tier name summarizes on the turn\'s model');

            putenv('CANDY_CODE_SUMMARY_MODEL=opus');
            self::assertSame('served/opus', LaunchContext::summaryModel(), 'the variable is dialed too');

            putenv('CANDY_CODE_SUMMARY_MODEL');
            $this->writeConfig(['modelAliases' => ['cheap' => 'inherit'], 'summaryModel' => 'cheap']);
            self::assertNull(LaunchContext::summaryModel());

            $this->writeConfig(['summaryModel' => 'typed/id']);
            self::assertSame('typed/id', LaunchContext::summaryModel());

            self::assertSame([ModelAliases::none()->tierNotice('haiku', 'summaryModel')], Bootstrap::launchNotices());
        } finally {
            $saved === false ? putenv('CANDY_CODE_SUMMARY_MODEL') : putenv('CANDY_CODE_SUMMARY_MODEL=' . $saved);
            LaunchNotices::reset();
        }
    }

    public function testTheFlagOutranksThePersistedModel(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);
        putenv('CANDY_CODE_PROVIDER=openai');
        Bootstrap::useModel('from-the-flag');

        self::assertSame('from-the-flag', Bootstrap::selectedProviderLabel()[1]);
    }

    /** `models` is layered, so the hand-authored settings.json counts too. */
    public function testTheUserSettingsFileCanPersistTheModel(): void
    {
        file_put_contents(
            $this->tempDir . '/home/.candy-code/' . LayeredSettings::USER_FILE,
            (string) json_encode(['models' => ['openai' => 'from-settings-json']]),
        );
        putenv('CANDY_CODE_PROVIDER=openai');

        self::assertSame('from-settings-json', Bootstrap::selectedProviderLabel()[1]);
    }

    /** A malformed entry is ignored, never sent: the provider default applies. */
    public function testAMalformedEntryFallsBackToTheProviderDefault(): void
    {
        $this->writeConfig(['models' => ['sglang' => ['not' => 'a string']]]);
        $default = (new \ReflectionProperty($backend = Bootstrap::backendFor('sglang'), 'model'))->getValue($backend);

        $this->writeConfig(['models' => ['sglang' => '   ']]);
        $blank = Bootstrap::backendFor('sglang');

        self::assertSame($default, (new \ReflectionProperty($blank, 'model'))->getValue($blank));
        self::assertNotSame('   ', $default);
    }

    /** No top-level `model` key: it is not layered and nothing reads it. */
    public function testATopLevelModelKeyIsStillInert(): void
    {
        $this->writeConfig(['model' => 'a-flat-model']);
        putenv('CANDY_CODE_PROVIDER=openai');

        self::assertNotSame('a-flat-model', Bootstrap::selectedProviderLabel()[1]);
        self::assertNotContains('model', LayeredSettings::LAYERED_KEYS);
        self::assertContains('models', LayeredSettings::LAYERED_KEYS);
        self::assertNotContains('models', LayeredSettings::PROJECT_TIER_KEYS);
    }

    /**
     * AUD §2 #54: the launch reads `$CANDY_CODE_MODEL` through the same typed
     * resolver the settings view explains `models` with, so the value the view
     * shows as "set by $CANDY_CODE_MODEL" is the value the launch runs —
     * including a value with surrounding spaces, which neither path trims.
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('environmentModels')]
    public function testTheEnvironmentModelResolvesIdenticallyOnTheLaunchAndTheTuiPaths(string $value): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);
        putenv('CANDY_CODE_MODEL=' . $value);

        $tui = $this->tuiResolution(['CANDY_CODE_MODEL' => $value], []);

        self::assertSame(SettingSource::Env, $tui->source);
        self::assertSame($tui->value, LaunchContext::selectedModelName('openai'));
        self::assertSame($value, LaunchContext::selectedModelName('openai'));
    }

    /** @return iterable<string, array{string}> */
    public static function environmentModels(): iterable
    {
        yield 'a plain id' => ['from-the-environment'];
        yield 'surrounding spaces kept' => [' spaced-model '];
        yield 'a zero is a value, not a disable flag' => ['0'];
    }

    public function testAnEmptyEnvironmentModelIsAbsentOnBothPaths(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);
        putenv('CANDY_CODE_MODEL=');

        self::assertNotSame(SettingSource::Env, $this->tuiResolution(['CANDY_CODE_MODEL' => ''], [])->source);
        self::assertSame('gpt-persisted', LaunchContext::selectedModelName('openai'), 'empty is absence: the persisted entry answers');
    }

    public function testTheFlagOutranksTheEnvironmentOnBothPaths(): void
    {
        putenv('CANDY_CODE_MODEL=from-the-environment');
        Bootstrap::useModel('from-the-flag');

        $tui = $this->tuiResolution(['CANDY_CODE_MODEL' => 'from-the-environment'], ['--model' => 'from-the-flag']);

        self::assertSame(SettingSource::Flag, $tui->source);
        self::assertSame($tui->value, LaunchContext::selectedModelName('openai'));
    }

    /**
     * The settings view the launch actually builds (the closure handed to
     * App::withSettingsSources() delegates to LaunchContext::settingsSources())
     * sees `--model` as a Flag, so it says "set by --model" for the model the
     * launch runs rather than the persisted entry or the default.
     */
    public function testTheLaunchBuiltSettingsViewReportsTheModelFlag(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);
        Bootstrap::useModel('from-the-flag');

        $definition = SettingsSchema::byKey('models');
        self::assertNotNull($definition);
        $view = LaunchContext::settingsSources(null)->resolver->resolve($definition);

        self::assertSame(SettingSource::Flag, $view->source);
        self::assertSame('from-the-flag', $view->value);
        self::assertSame($view->value, LaunchContext::selectedModelName('openai'));
        self::assertSame('from-the-flag', LaunchContext::settingsFlags()['--model'] ?? null);
    }

    public function testWithoutTheFlagTheLaunchBuiltSettingsViewCarriesNoModelFlag(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);

        $definition = SettingsSchema::byKey('models');
        self::assertNotNull($definition);
        $view = LaunchContext::settingsSources(null)->resolver->resolve($definition);

        self::assertNotSame(SettingSource::Flag, $view->source);
        self::assertArrayNotHasKey('--model', LaunchContext::settingsFlags());
    }

    /**
     * The headless doors keep the `models` row they printed before CC-4-2: the
     * `config` subcommand and serve's settings methods explain no launch flag,
     * so `--model` does not turn the persisted entry into a locked Flag there
     * (the step's acceptance keeps every existing observable value; changing
     * these doors is an owner call). The TUI view still gains `--model`.
     */
    public function testTheConfigSubcommandKeepsThePersistedModelsRowUnderTheModelFlag(): void
    {
        $this->writeConfig(['models' => ['openai' => 'gpt-persisted']]);
        Bootstrap::useModel('from-the-flag');
        Bootstrap::usePermissionMode('plan');

        $cwd = (string) getcwd();
        chdir($this->tempDir);
        try {
            ob_start();
            $rc = \SugarCraft\Code\Cli\Subcommands::dispatch(
                \SugarCraft\Code\Cli\ArgvParser::parse(['candy-code', 'config', 'show', '--sources', '--json']),
            );
            $stdout = (string) ob_get_clean();
        } finally {
            chdir($cwd);
        }

        self::assertSame(\SugarCraft\Code\Cli\NonInteractive::EXIT_OK, $rc, $stdout);
        $decoded = json_decode(trim($stdout), true);
        self::assertIsArray($decoded, $stdout);
        $rows = array_column($decoded['result']['settings'] ?? [], null, 'key');
        self::assertArrayHasKey('models', $rows, $stdout);
        self::assertSame(['openai' => 'gpt-persisted'], $rows['models']['value']);
        self::assertSame(SettingSource::UserConfig->value, $rows['models']['source']);
        self::assertFalse($rows['models']['locked']);
        self::assertNotSame(SettingSource::Flag->value, $rows['permissionMode']['source'] ?? null);

        // The TUI view keeps both flags.
        self::assertSame(['--permission-mode' => 'plan', '--model' => 'from-the-flag'], LaunchContext::settingsFlags());

        // Serve's settings methods are the other headless door: neither door
        // hands fromLaunch() the TUI's flag list.
        foreach ([\SugarCraft\Code\Cli\Subcommands::class, \SugarCraft\Code\Protocol\Methods\SettingsMethods::class] as $door) {
            $code = (string) file_get_contents((string) (new \ReflectionClass($door))->getFileName());
            self::assertStringNotContainsString('LaunchContext::settingsFlags()', $code, $door);
        }
    }

    /**
     * @param array<string, string> $env
     * @param array<string, mixed> $flags
     */
    private function tuiResolution(array $env, array $flags): \SugarCraft\Code\Config\Settings\ResolvedSetting
    {
        $definition = SettingsSchema::byKey('models');
        self::assertNotNull($definition);

        return SettingsSources::fromLaunch(null, null, $this->tempDir . '/home/.candy-code', Bootstrap::userConfigPath(), $env, $flags)
            ->resolver->resolve($definition);
    }

    /** @param array<string, mixed> $config */
    private function writeConfig(array $config): void
    {
        file_put_contents($this->tempDir . '/home/.candy-code/config.json', (string) json_encode($config));
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }

        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : @unlink($path);
        }

        @rmdir($dir);
    }
}
