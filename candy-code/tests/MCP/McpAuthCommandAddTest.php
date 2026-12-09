<?php

declare(strict_types=1);

namespace SugarCraft\Code\Tests\MCP;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SugarCraft\Code\Chat;
use SugarCraft\Code\Commands\McpAuthCommand;
use SugarCraft\Code\MCP\McpAuthStore;
use SugarCraft\Code\Tests\Support\RemovesTempDirHoldingLockSidecarsTrait;
use SugarCraft\McpClient\OAuthClientRegistration;

/**
 * P3-7 S4: the `mcp auth add` command pair rode OAuthClientRegistrationTest
 * before the registration class moved into sugar-mcp-client; the command and
 * the store facade are host surfaces, so these pins ride them here. The
 * library copy keeps every registration-level test.
 */
final class McpAuthCommandAddTest extends TestCase
{
    use RemovesTempDirHoldingLockSidecarsTrait;

    private string $tempDir;

    private string $authFilePath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/oauth_add_test_' . uniqid((string) getmypid(), true);
        mkdir($this->tempDir, 0700, true);
        $this->authFilePath = $this->tempDir . '/auth.json';
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        // Dot-entries included: AtomicJsonFile keeps its `.<name>.lock`
        // sidecar for the life of the directory (glob('…/*') missed it).
        self::removeTempDirEvenWithLockSidecars($this->tempDir);
    }

    public function testAddCommandStoresATokenWithoutExpiresInWithUnknownExpiry(): void
    {
        $serverUrl = 'https://add-noexp.example.com/mcp';
        $store = new McpAuthStore(new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode(['client_id' => 'cid-n', 'registration_access_token' => 'reg-n'])),
            new Response(200, [], (string) json_encode(['access_token' => 'at-n'])),
        ]), $this->authFilePath));

        ob_start();
        $rc = (new McpAuthCommand($store))->execute(new Chat([]), ['add', $serverUrl, 'https://add-noexp.example.com/register', 'https://add-noexp.example.com/token']);
        $output = (string) ob_get_clean();

        $this->assertSame(0, $rc, $output);
        $this->assertSame('at-n', $this->onDisk()[$serverUrl]['accessToken']);
        $this->assertNull($this->onDisk()[$serverUrl]['expiresAt']);
    }

    public function testAddCommandPersistsRefreshEndpoints(): void
    {
        $serverUrl = 'https://add-arm.example.com/mcp';
        $registrationUrl = 'https://add-arm.example.com/register';
        $tokenUrl = 'https://add-arm.example.com/token';

        $httpClient = new Client(['handler' => HandlerStack::create(new MockHandler([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'client_id' => 'cid-add',
                'client_secret' => 'secret-add',
                'registration_access_token' => 'reg-add',
                'registration_client_uri' => 'https://add-arm.example.com/register/cid-add',
            ])),
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'access_token' => 'at-add',
                'refresh_token' => 'rt-add',
                'expires_in' => 3600,
            ])),
        ]))]);

        $store = new McpAuthStore(new OAuthClientRegistration($httpClient, $this->authFilePath));

        ob_start();
        $rc = (new McpAuthCommand($store))->execute(new Chat([]), ['add', $serverUrl, $registrationUrl, $tokenUrl]);
        $output = (string) ob_get_clean();

        $this->assertSame(0, $rc, $output);

        $persisted = (new OAuthClientRegistration(new Client(), $this->authFilePath))->loadAuth();

        $this->assertArrayHasKey($serverUrl, $persisted);
        $this->assertSame($tokenUrl, $persisted[$serverUrl]->tokenUrl);
        $this->assertSame($registrationUrl, $persisted[$serverUrl]->registrationUrl);
        $this->assertSame('at-add', $persisted[$serverUrl]->accessToken);
        $this->assertSame('https://add-arm.example.com/register/cid-add', $persisted[$serverUrl]->registrationClientUri, 'the RFC 7592 management URI is carried onto the row');
    }

    /**
     * @param list<Response|callable> $queue
     */
    private function clientAnswering(array $queue): Client
    {
        return new Client(['handler' => HandlerStack::create(new MockHandler($queue))]);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function onDisk(): array
    {
        return json_decode((string) file_get_contents($this->authFilePath), true, 512, JSON_THROW_ON_ERROR);
    }
}
