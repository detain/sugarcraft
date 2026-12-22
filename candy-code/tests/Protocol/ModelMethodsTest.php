<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\Protocol;

use OpenAI\Contracts\ClientContract;
use PHPUnit\Framework\TestCase;
use React\EventLoop\Loop;
use React\Http\HttpServer;
use React\Http\Message\Response;
use React\Socket\SocketServer;
use SugarCraft\Code\Backend;
use SugarCraft\Code\Backend\EngineBackend;
use SugarCraft\Code\Cli\Bootstrap;
use SugarCraft\Code\Config\Settings\SettingsWriter;
use SugarCraft\Code\Host\SessionHub;
use SugarCraft\Code\Host\WorkspaceContext;
use SugarCraft\Code\Protocol\Dispatcher;
use SugarCraft\Code\Protocol\ErrorCode;
use SugarCraft\Code\Protocol\Scope;
use SugarCraft\Code\Protocol\ServerContext;
use SugarCraft\Code\Providers\AnthropicProvider;
use SugarCraft\Code\Providers\CustomProvider;
use SugarCraft\Code\Providers\ModelCatalog;
use SugarCraft\Code\Providers\ModelMetadata;
use SugarCraft\Code\Providers\OpenAIProvider;
use SugarCraft\Code\Server\ServerConfig;
use SugarCraft\Code\Session\EnhancedSessionStore;
use SugarCraft\Code\Tests\Server\Support\ProtocolFixture;
use SugarCraft\Code\Tests\Server\Support\WireClient;
use SugarCraft\Code\Tests\Support\BackendSelectionEnvSandboxTrait;
use SugarCraft\Code\Tests\Support\HomeSandboxTrait;

/**
 * A client's model picker and status bar: the rows `models.list` answers, the
 * effort and fast-lane dials a session summary carries, and the spend cap.
 */
final class ModelMethodsTest extends TestCase
{
    use BackendSelectionEnvSandboxTrait;
    use HomeSandboxTrait;

    private string $sandbox = '';

    private string|false $optOut = false;

    private ?SocketServer $endpoint = null;

    private ?Dispatcher $dispatcher = null;

    protected function setUp(): void
    {
        $this->sandbox = \sys_get_temp_dir() . '/crush-models-' . \bin2hex(\random_bytes(6));
        \mkdir($this->sandbox . '/project', 0o700, true);
        $this->useHomeSandbox($this->sandbox . '/home');
        $this->clearBackendSelectionEnv();
        Bootstrap::useConfigPath(null);
        $this->optOut = \getenv(ModelMetadata::OPT_OUT_ENV);
        ModelCatalog::resetForTesting();
    }

    protected function tearDown(): void
    {
        $this->dispatcher?->stop('test over');
        $this->endpoint?->close();
        \putenv(ModelMetadata::OPT_OUT_ENV . ($this->optOut === false ? '' : '=' . $this->optOut));
        ModelCatalog::resetForTesting();
        Bootstrap::useConfigPath(null);
        $this->restoreBackendSelectionEnv();
        $this->restoreHomeSandbox();
        ProtocolFixture::removeTree($this->sandbox);
    }

    public function testTheListNamesTheRunningSavedAndConfiguredModels(): void
    {
        Bootstrap::writeUserConfig([
            'models' => ['anthropic' => 'claude-saved'],
            'modelAliases' => ['big' => 'claude-opus-5'],
            'providers' => ['house' => ['type' => 'custom', 'baseUrl' => 'http://secret.example.invalid/v1', 'model' => 'house-model']],
        ], []);

        $answer = $this->client($this->anthropic())->call('models.list', ['sessionId' => 's']);

        $rows = \array_values(\array_filter($answer['items'], static fn (array $row): bool => $row['provider'] === 'anthropic'));
        self::assertSame(['provider' => 'anthropic', 'model' => 'claude-opus-5', 'current' => true, 'aliases' => ['big']], $rows[0]);
        self::assertSame(['provider' => 'anthropic', 'model' => 'claude-saved', 'current' => false], $rows[1]);
        self::assertCount(1, \array_filter($answer['items'], static fn (array $row): bool => $row['current']));
        self::assertContains(['provider' => 'house', 'model' => 'house-model', 'current' => false], $answer['items']);
        self::assertStringNotContainsString('secret.example', (string) \json_encode($answer), 'a provider\'s address is not a client\'s to read');
    }

    public function testAViewerDoesNotReadTheList(): void
    {
        $this->client($this->anthropic())->call('models.list', ['sessionId' => 's']);
        self::assertNotNull($this->dispatcher);
        $viewer = WireClient::open($this->dispatcher, 'viewer', scopes: [Scope::Read->value]);
        $viewer->hello();

        $refused = $viewer->request('models.list', ['sessionId' => 's']);

        self::assertArrayNotHasKey('result', $refused);
        self::assertSame(ErrorCode::Forbidden->value, $refused['error']['code']);
    }

    public function testTheRunningProvidersEndpointNamesItsModels(): void
    {
        $base = $this->endpoint(static fn (): Response => Response::json(['data' => [['id' => 'served-a'], ['id' => 'served-b']]]));

        $answer = $this->client($this->openai($base))->call('models.list', ['sessionId' => 's']);

        $models = \array_column(\array_filter($answer['items'], static fn (array $row): bool => $row['provider'] === 'openai'), 'model');
        self::assertContains('served-a', $models);
        self::assertContains('served-b', $models);
    }

    public function testAProviderThatDoesNotAnswerCostsOnlyItsRows(): void
    {
        $base = $this->endpoint(static fn (): Response => new Response(500));

        $answer = $this->client($this->openai($base))->call('models.list', ['sessionId' => 's']);

        self::assertContains(['provider' => 'openai', 'model' => 'gpt-x', 'current' => true], $answer['items']);
    }

    public function testAnEndpointThatComesBackIsAskedAgain(): void
    {
        $now = 1000.0;
        ModelCatalog::useClockForTesting(static function () use (&$now): float {
            return $now;
        });
        $asked = 0;
        $base = $this->endpoint(static function () use (&$asked): Response {
            return ++$asked === 1 ? new Response(500) : Response::json(['data' => [['id' => 'back-again']]]);
        });
        $client = $this->client($this->openai($base));
        $models = static fn (): array => \array_column($client->call('models.list', ['sessionId' => 's'])['items'], 'model');

        self::assertNotContains('back-again', $models());
        $now += ModelCatalog::RETRY_SECONDS - 1;
        self::assertNotContains('back-again', $models());
        self::assertSame(1, $asked, 'an endpoint that is down is left alone for a while');
        $now += 1;
        self::assertContains('back-again', $models());
        self::assertContains('back-again', $models());
        self::assertSame(2, $asked, 'an answer is kept');
    }

    public function testTwoCallsAtOnceShareOneRequestAndBothGetItsRows(): void
    {
        $asked = 0;
        $base = $this->endpoint(static function () use (&$asked): Response {
            ++$asked;

            return Response::json(['data' => [['id' => 'served-a']]]);
        });
        $backend = $this->openai($base);
        $client = $this->client($backend);
        $client->call('session.get', ['sessionId' => 's']);
        $provider = $backend->provider();
        self::assertInstanceOf(OpenAIProvider::class, $provider);
        self::assertNotNull(ModelCatalog::prefetchAsync($provider), 'the first caller asks');

        self::assertContains('served-a', \array_column($client->call('models.list', ['sessionId' => 's'])['items'], 'model'));
        self::assertSame(1, $asked);
        self::assertNull(ModelCatalog::pending($provider));
    }

    public function testAnOpenAiCompatibleGatewayIsAskedToo(): void
    {
        $base = $this->endpoint(static fn (): Response => Response::json(['data' => [['id' => 'gateway-model']]]));
        $this->openai($base);

        $answer = $this->client(EngineBackend::new(new CustomProvider('house', $base, 'house-model', null, new \GuzzleHttp\Client(), true, true), 'house-model'))->call('models.list', ['sessionId' => 's']);

        self::assertContains('gateway-model', \array_column($answer['items'], 'model'));
    }

    public function testASummaryCarriesTheDialsAModelHas(): void
    {
        $client = $this->client($this->anthropic());
        $client->call('session.get', ['sessionId' => 's']);
        $summary = static fn (): array => $client->call('session.list')['items'][0];

        $levels = $client->call('server.info')['effortLevels'];
        self::assertSame('auto', $levels[0]);
        self::assertContains('high', $levels);
        self::assertSame(['auto', false], [$summary()['effort'], $summary()['fast']]);

        $client->call('command.exec', ['sessionId' => 's', 'name' => 'effort', 'args' => 'high']);
        $client->call('command.exec', ['sessionId' => 's', 'name' => 'fast', 'args' => 'on']);
        self::assertSame(['high', true], [$summary()['effort'], $summary()['fast']]);

        $told = $client->events('session.updated');
        self::assertTrue(\end($told)['data']['fast'], 'every window hears of it');
    }

    public function testASnapshotCarriesTheSpendCapOfTheServer(): void
    {
        self::assertSame(2.5, $this->client($this->anthropic(), 2.5)->call('session.get', ['sessionId' => 's'])['spendCapUsd']);
        $this->dispatcher?->stop('next');
        self::assertArrayNotHasKey('spendCapUsd', $this->client($this->anthropic(), id: 't')->call('session.get', ['sessionId' => 't']), 'no cap, no key');
    }

    public function testAModelWithoutADialSaysSo(): void
    {
        $client = $this->client(EngineBackend::new(new OpenAIProvider($this->createStub(ClientContract::class), 'gpt-4o'), 'gpt-4o'));
        $client->call('session.get', ['sessionId' => 's']);

        self::assertNull($client->call('session.list')['items'][0]['effort']);
    }

    private function anthropic(): EngineBackend
    {
        return EngineBackend::new(new AnthropicProvider('sk-test', 'https://api.anthropic.invalid', 'claude-opus-5'), 'claude-opus-5');
    }

    private function openai(string $base): EngineBackend
    {
        \putenv(ModelMetadata::OPT_OUT_ENV);
        // The community table is not this test's business, and reading it could refresh it.
        (new \ReflectionProperty(ModelCatalog::class, 'litellm'))->setValue(null, \array_fill_keys(['anthropic', 'claude', 'openai', 'bedrock', 'vertex'], []));

        return EngineBackend::new(new OpenAIProvider($this->createStub(ClientContract::class), 'gpt-x', modelsBaseUrl: $base), 'gpt-x');
    }

    /** @param \Closure(): Response $answer */
    private function endpoint(\Closure $answer): string
    {
        $this->endpoint = new SocketServer('127.0.0.1:0');
        (new HttpServer(static fn (): Response => $answer()))->listen($this->endpoint);

        return \str_replace('tcp://', 'http://', (string) $this->endpoint->getAddress()) . '/v1';
    }

    private function client(Backend $backend, ?float $maxCostUsd = null, string $id = 's'): WireClient
    {
        $store = new EnhancedSessionStore($this->sandbox . '/session.db');
        $store->createSession($id, 'p', 'm');
        $root = $this->sandbox . '/project';
        $workspace = WorkspaceContext::new(root: $root, sessionStore: $store, backend: $backend, maxCostUsd: $maxCostUsd)->withService(
            SettingsWriter::class,
            SettingsWriter::new(Bootstrap::userConfigPath(), static fn (array $set, array $unset) => Bootstrap::writeUserConfig($set, $unset)),
        );
        $context = ServerContext::new(SessionHub::new($workspace), ServerConfig::new($this->sandbox)->withRoot($root), 'models', Loop::get());
        $this->dispatcher = Dispatcher::new($context);
        $client = WireClient::open($this->dispatcher, 'models-client')->withTick(static function (): void {
        });
        $client->hello();

        return $client;
    }
}
