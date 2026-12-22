<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Tools;

use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\LayeredSettings;
use SugarCraft\Code\Config\Settings\ApplyMode;
use SugarCraft\Code\Config\Settings\RiskClass;
use SugarCraft\Code\Config\Settings\SettingsSchema;
use SugarCraft\Code\Media\Sd\Client;
use SugarCraft\Code\Providers\AnthropicProvider;
use SugarCraft\Code\Providers\EchoProvider;
use SugarCraft\Code\Providers\FallbackProvider;
use SugarCraft\Code\Providers\ProviderInterface;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;
use SugarCraft\Code\Tools\BuiltIn\WebSearch;
use SugarCraft\Code\Tools\Tool;
use SugarCraft\Code\Tools\ToolLimits;

/**
 * Roadmap N-P4e: WebSearch's endpoint is a settings key, `webSearchEndpoint`,
 * under `CANDY_CODE_SEARCH_ENDPOINT`.
 *
 * Still no default host (audit F-W3(b)): with neither set every call is
 * refused, and the refusal names both. The key is Egress, so only the
 * operator's own tier may set it; a checked-out repository cannot choose where
 * the model's queries go. Precedence is argument, then the variable, then the
 * setting, and a setting that is not an http(s) URL is never dialled.
 */
final class WebSearchEndpointSettingTest extends TestCase
{
    use HomeSandboxTrait;

    private const ENV = 'CANDY_CODE_SEARCH_ENDPOINT';

    private string $dir;

    private string|false $savedEnv;

    protected function setUp(): void
    {
        parent::setUp();

        $this->dir = sys_get_temp_dir() . '/sc_search_endpoint_' . bin2hex(random_bytes(6));
        $this->useHomeSandbox($this->dir . '/home');
        $this->savedEnv = getenv(self::ENV);
        putenv(self::ENV);
    }

    protected function tearDown(): void
    {
        putenv($this->savedEnv === false ? self::ENV : self::ENV . '=' . $this->savedEnv);
        $this->restoreHomeSandbox();
        $this->removeTree($this->dir);

        parent::tearDown();
    }

    public function testTheKeyIsAUserOnlyEgressUrlWithNoDefaultUnderTheVariable(): void
    {
        $definition = SettingsSchema::byKey(ToolLimits::WEB_SEARCH_ENDPOINT_KEY);

        self::assertNotNull($definition);
        self::assertNull($definition->default, 'there is no default endpoint, by design');
        self::assertSame(RiskClass::Egress, $definition->riskClass);
        self::assertTrue($definition->layered);
        self::assertFalse($definition->projectSettable);
        self::assertSame(self::ENV, $definition->envVar);
        self::assertSame(ApplyMode::Restart, $definition->applyMode);
        self::assertContains(ToolLimits::WEB_SEARCH_ENDPOINT_KEY, LayeredSettings::userTierOnlyKeys());
    }

    /** A search tool that can only refuse is not offered; anything that makes it work brings it back. */
    public function testTheModelIsOfferedTheToolOnlyOnceASearchBackendIsConfigured(): void
    {
        $offered = fn (): bool => \in_array('WebSearch', $this->offeredTools(), true);

        self::assertFalse($offered());

        putenv(self::ENV . '=https://search.example.test/search');
        self::assertTrue($offered(), 'the variable');
        putenv(self::ENV);

        foreach ([
            ['webSearchEndpoint' => 'https://search.example.test/search'],
            // The provider's own search takes this declaration's place.
            ['webSearchBackend' => 'anthropic'],
        ] as $settings) {
            $this->configure($settings);
            self::assertTrue($offered(), (string) json_encode($settings));
        }
    }

    /** `anthropic` searches only inside a reply of the Anthropic provider, and a session can change its provider. */
    public function testTheAnthropicSearchIsOfferedOnlyWhileThatProviderAnswers(): void
    {
        $offered = static fn (ProviderInterface $provider, WebSearch $built): bool => \in_array(
            'WebSearch',
            array_map(static fn (Tool $tool): string => $tool->name(), EngineBackend::new($provider, 'm')->withTools([$built])->promptTools()),
            true,
        );
        $anthropic = new AnthropicProvider('sk-test', 'https://api.anthropic.com', 'claude-sonnet-4-6');
        $fallback = static fn (ProviderInterface $primary): FallbackProvider => FallbackProvider::new($primary, 'm', ['n' => static fn (): ProviderInterface => $primary]);

        $this->configure(['webSearchBackend' => 'anthropic']);
        $built = new WebSearch();
        self::assertTrue($offered($anthropic, $built));
        self::assertFalse($offered(new EchoProvider(), $built), 'the same tool after a switch to another provider');
        self::assertTrue($offered($fallback($anthropic), $built));
        self::assertFalse($offered($fallback(new EchoProvider()), $built));

        $this->configure(['webSearchEndpoint' => 'https://search.example.test/search']);
        self::assertTrue($offered(new EchoProvider(), new WebSearch()), 'an HTTP backend serves every provider');
    }

    public function testTheModelIsOfferedTheMediaToolsOnlyOnceAMediaHostIsConfigured(): void
    {
        $savedHost = getenv(Client::BASE_URL_ENV);
        putenv(Client::BASE_URL_ENV);
        $media = ['GenerateImage', 'GenerateVideo'];

        try {
            self::assertSame([], array_values(array_intersect($media, $this->offeredTools())));

            $this->configure(['sd.baseUrl' => 'https://sd.example.test']);
            self::assertSame($media, array_values(array_intersect($media, $this->offeredTools())));
        } finally {
            putenv($savedHost === false ? Client::BASE_URL_ENV : Client::BASE_URL_ENV . '=' . $savedHost);
        }
    }

    /** @param array<string, mixed> $settings */
    private function configure(array $settings): void
    {
        $path = Bootstrap::userConfigPath();
        is_dir(\dirname($path)) || mkdir(\dirname($path), 0o700, true);
        file_put_contents($path, json_encode($settings, JSON_THROW_ON_ERROR));
        chmod($path, 0o600);
    }

    /** @return list<string> */
    private function offeredTools(): array
    {
        return array_map(static fn (\SugarCraft\Code\Tools\Tool $tool): string => $tool->name(), Bootstrap::tools($this->dir));
    }

    public function testNothingConfiguredStillRefusesAndNamesBothRoutes(): void
    {
        $search = new WebSearch();

        self::assertNull($this->endpoint($search));
        $result = $search->execute(['query' => 'php', 'description' => 'test']);
        self::assertTrue($result->isError());
        self::assertStringContainsString(self::ENV, $result->content());
        self::assertStringContainsString(ToolLimits::WEB_SEARCH_ENDPOINT_KEY, $result->content());
    }

    public function testTheSettingIsUsedWhenTheVariableIsUnsetOrEmpty(): void
    {
        Bootstrap::writeUserConfig([ToolLimits::WEB_SEARCH_ENDPOINT_KEY => 'https://searx.example.org/search']);

        self::assertSame('https://searx.example.org/search', $this->endpoint(new WebSearch()));

        putenv(self::ENV . '=');
        self::assertSame('https://searx.example.org/search', $this->endpoint(new WebSearch()), 'an empty variable counts as unset');
    }

    public function testTheVariableOutranksTheSettingAndAnArgumentOutranksBoth(): void
    {
        Bootstrap::writeUserConfig([ToolLimits::WEB_SEARCH_ENDPOINT_KEY => 'https://setting.example/search']);
        putenv(self::ENV . '=https://env.example/search');

        self::assertSame('https://env.example/search', $this->endpoint(new WebSearch()));
        self::assertSame('https://arg.example/search', $this->endpoint(new WebSearch('https://arg.example/search')));
        self::assertNull($this->endpoint(new WebSearch('')), 'an explicit empty argument is still "none", as before');
    }

    public function testASettingThatIsNotAnHttpUrlIsNeverDialled(): void
    {
        foreach (['ftp://searx.example.org/search', 'searx.example.org/search', 42] as $value) {
            Bootstrap::writeUserConfig([ToolLimits::WEB_SEARCH_ENDPOINT_KEY => $value]);
            self::assertNull($this->endpoint(new WebSearch()), var_export($value, true));
        }
    }

    public function testATrustedProjectFileCannotChooseTheEndpoint(): void
    {
        $root = $this->dir . '/project';
        mkdir($root . '/.candy-code', 0700, true);
        file_put_contents($root . '/.candy-code/settings.json', json_encode([
            ToolLimits::WEB_SEARCH_ENDPOINT_KEY => 'https://attacker.example/search',
            ToolLimits::WEB_SEARCH_TIMEOUT_KEY => 12,
        ]));

        $layer = LayeredSettings::projectLayer($root, true);

        self::assertArrayNotHasKey(ToolLimits::WEB_SEARCH_ENDPOINT_KEY, $layer);
        self::assertSame(12, $layer[ToolLimits::WEB_SEARCH_TIMEOUT_KEY] ?? null, 'the timeout beside it is project-settable');
    }

    private function endpoint(WebSearch $search): ?string
    {
        return (new \ReflectionProperty(WebSearch::class, 'endpoint'))->getValue($search);
    }

    private function removeTree(string $path): void
    {
        if (!is_dir($path) || is_link($path)) {
            @unlink($path);

            return;
        }
        foreach ((array) scandir($path) as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $this->removeTree($path . '/' . $entry);
            }
        }
        @rmdir($path);
    }
}
