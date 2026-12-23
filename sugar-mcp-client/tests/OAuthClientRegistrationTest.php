<?php

declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\TestCase;
use SugarCraft\McpClient\AuthEntry;
use SugarCraft\McpClient\OAuthClientRegistration;
use SugarCraft\McpClient\Tests\Support\RemovesTempDirHoldingLockSidecarsTrait;

// AuthEntry is defined in the same file as OAuthClientRegistration
require_once __DIR__ . '/../src/OAuthClientRegistration.php';

/**
 * @see OAuthClientRegistration
 * @see AuthEntry
 */
final class OAuthClientRegistrationTest extends TestCase
{
    private string $tempDir;
    private string $authFilePath;

    use RemovesTempDirHoldingLockSidecarsTrait;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tempDir = sys_get_temp_dir() . '/oauth_test_' . uniqid((string) getmypid(), true);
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

    // =========================================================================
    // AuthEntry Tests
    // =========================================================================

    public function testAuthEntryRoundTrip(): void
    {
        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'access-token-456',
            refreshToken: 'refresh-token-789',
            expiresAt: time() + 3600,
            scopes: ['read', 'write'],
        );

        $array = $entry->toArray();
        $restored = AuthEntry::fromArray($array);

        $this->assertSame($entry->clientId, $restored->clientId);
        $this->assertSame($entry->clientSecret, $restored->clientSecret);
        $this->assertSame($entry->registrationAccessToken, $restored->registrationAccessToken);
        $this->assertSame($entry->accessToken, $restored->accessToken);
        $this->assertSame($entry->refreshToken, $restored->refreshToken);
        $this->assertSame($entry->expiresAt, $restored->expiresAt);
        $this->assertSame($entry->scopes, $restored->scopes);
    }

    public function testAuthEntryFromArrayWithMissingFields(): void
    {
        $entry = AuthEntry::fromArray(['clientId' => 'cid']);

        $this->assertSame('cid', $entry->clientId);
        $this->assertSame('', $entry->clientSecret);
        $this->assertSame('', $entry->registrationAccessToken);
        $this->assertSame('', $entry->accessToken);
        $this->assertSame('', $entry->refreshToken);
        $this->assertNull($entry->expiresAt);
        $this->assertSame([], $entry->scopes);
        // E695 keys may be ABSENT ENTIRELY on a pre-E695 auth.json — fromArray
        // defaults both to '' (r77-rv-la MINOR-2: the on-disk legacy shape was
        // only proven by a reviewer's temp probe; this pins it in the suite).
        $this->assertSame('', $entry->tokenUrl);
        $this->assertSame('', $entry->registrationUrl);
    }

    public function testAuthEntryIsExpired(): void
    {
        $expired = new AuthEntry(
            clientId: 'c',
            clientSecret: '',
            registrationAccessToken: '',
            accessToken: '',
            refreshToken: '',
            expiresAt: time() - 10,
            scopes: [],
        );

        $valid = new AuthEntry(
            clientId: 'c',
            clientSecret: '',
            registrationAccessToken: '',
            accessToken: '',
            refreshToken: '',
            expiresAt: time() + 3600,
            scopes: [],
        );

        $this->assertTrue($expired->isExpired());
        $this->assertFalse($valid->isExpired());
    }

    public function testAuthEntryExpiresWithin(): void
    {
        $entry = new AuthEntry(
            clientId: 'c',
            clientSecret: '',
            registrationAccessToken: '',
            accessToken: '',
            refreshToken: '',
            expiresAt: time() + 60,
            scopes: [],
        );

        $this->assertTrue($entry->expiresWithin(120));
        $this->assertFalse($entry->expiresWithin(30));
    }

    // =========================================================================
    // loadAuth / saveAuth Tests
    // =========================================================================

    public function testLoadAuthReturnsEmptyArrayWhenFileDoesNotExist(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath . '/nonexistent.json');
        $this->assertSame([], $ocr->loadAuth());
    }

    public function testLoadAuthReturnsEmptyArrayWhenFileContainsInvalidJson(): void
    {
        file_put_contents($this->authFilePath, 'not valid json');
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);
        $this->assertSame([], $ocr->loadAuth());
    }

    public function testSaveAndLoadAuthRoundTrip(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'access-token-456',
            refreshToken: 'refresh-token-789',
            expiresAt: time() + 3600,
            scopes: ['read'],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);

        $loaded = $ocr->loadAuth();
        $this->assertArrayHasKey('https://example.com/mcp', $loaded);
        $this->assertSame('client-123', $loaded['https://example.com/mcp']->clientId);
        $this->assertSame('access-token-456', $loaded['https://example.com/mcp']->accessToken);
        $this->assertSame(['read'], $loaded['https://example.com/mcp']->scopes);
    }

    public function testAuthFilePermissionsAre0600(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'access-token-456',
            refreshToken: 'refresh-token-789',
            expiresAt: time() + 3600,
            scopes: [],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);

        $perms = fileperms($this->authFilePath) & 0777;
        $this->assertSame(0600, $perms, 'Auth file must have 0600 (owner-only) permissions');
    }

    public function testDeleteAuthRemovesEntry(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'c',
            clientSecret: '',
            registrationAccessToken: '',
            accessToken: '',
            refreshToken: '',
            expiresAt: time() + 3600,
            scopes: [],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);
        $ocr->deleteAuth('https://example.com/mcp');

        $this->assertSame([], $ocr->loadAuth());
    }

    // =========================================================================
    // getValidAuth Tests
    // =========================================================================

    public function testGetValidAuthReturnsNullWhenNoEntryExists(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);
        $result = $ocr->getValidAuth('https://example.com/mcp', 'https://example.com/token');
        $this->assertNull($result);
    }

    public function testGetValidAuthReturnsEntryWhenNotExpired(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'access-token-456',
            refreshToken: 'refresh-token-789',
            expiresAt: time() + 3600,
            scopes: ['read'],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);

        $result = $ocr->getValidAuth('https://example.com/mcp', 'https://example.com/token');
        $this->assertNotNull($result);
        $this->assertSame('client-123', $result->clientId);
        $this->assertSame('access-token-456', $result->accessToken);
    }

    public function testGetValidAuthRefreshesExpiredToken(): void
    {
        $mockResponse = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
            'expires_in' => 7200,
        ]));

        $mock = new MockHandler([$mockResponse]);
        $handlerStack = HandlerStack::create($mock);
        $httpClient = new Client(['handler' => $handlerStack]);

        $ocr = new OAuthClientRegistration($httpClient, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'old-access-token',
            refreshToken: 'refresh-token-789',
            expiresAt: time() - 100, // expired
            scopes: ['read'],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);

        $result = $ocr->getValidAuth('https://example.com/mcp', 'https://example.com/token');

        $this->assertNotNull($result);
        $this->assertSame('new-access-token', $result->accessToken);
        $this->assertSame('new-refresh-token', $result->refreshToken);
        $this->assertGreaterThan(time(), $result->expiresAt);
    }

    public function testGetValidAuthRefreshesWithinBufferWindow(): void
    {
        $mockResponse = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => 'new-access-token',
            'refresh_token' => 'new-refresh-token',
            'expires_in' => 7200,
        ]));

        $mock = new MockHandler([$mockResponse]);
        $handlerStack = HandlerStack::create($mock);
        $httpClient = new Client(['handler' => $handlerStack]);

        $ocr = new OAuthClientRegistration($httpClient, $this->authFilePath);

        // Expires within the 300-second buffer window
        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'old-access-token',
            refreshToken: 'refresh-token-789',
            expiresAt: time() + 100, // within buffer, will trigger refresh
            scopes: ['read'],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);

        $result = $ocr->getValidAuth('https://example.com/mcp', 'https://example.com/token');

        $this->assertNotNull($result);
        $this->assertSame('new-access-token', $result->accessToken);
    }

    public function testGetValidAuthWithExpiredEntryAndEmptyRefreshTokenThrows(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'client-123',
            clientSecret: 'secret-abc',
            registrationAccessToken: 'reg-token-xyz',
            accessToken: 'expired-access-token',
            refreshToken: '', // empty — cannot be renewed without the user
            expiresAt: time() - 100,
            scopes: ['read'],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('has expired and the server issued no refresh token');

        $ocr->getValidAuth('https://example.com/mcp', 'https://example.com/token');
    }

    // =========================================================================
    // MCP-8: an expired refresh-less login asks for re-login; nothing is
    // persisted before a token exchange succeeds
    // =========================================================================

    /**
     * The audit repro. The old arm "re-registered" (a body-less PUT to the
     * registration endpoint), SAVED an entry whose access token was the new
     * client id with no expiry, and only then tried a client_credentials
     * grant. The server refused that grant, and the never-expiring
     * `Bearer cid2` stayed on disk for good. Now: the stored entry is
     * byte-for-byte what it was, and the error names the command to run.
     */
    public function testExpiredRefreshlessLoginLeavesTheStoreUntouchedAndAsksForReLogin(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode(['client_id' => 'cid2', 'registration_access_token' => 'rat2'])),
            new Response(400, [], (string) json_encode(['error' => 'unauthorized_client'])),
        ], $history), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->storeEntry('Z1', time() - 10));
        $before = (string) file_get_contents($this->authFilePath);

        $caught = null;
        try {
            // validAuthFor() is the per-request path; it used to hand the
            // stored registrationUrl in, which is what armed the old arm.
            $ocr->validAuthFor('https://z/mcp');
        } catch (\RuntimeException $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'an expired login with no refresh token must not be served');
        $this->assertStringContainsString('candy-code mcp auth login https://z/mcp', $caught->getMessage());
        $this->assertSame($before, (string) file_get_contents($this->authFilePath), 'the stored entry must be left exactly as it was');

        $stored = (new OAuthClientRegistration(null, $this->authFilePath))->loadAuth()['https://z/mcp'];
        $this->assertSame('Z1', $stored->accessToken, 'the client id must never be stored as a bearer token');
        $this->assertNotNull($stored->expiresAt);
        $this->assertTrue($stored->isExpired(), 'the entry is still the honest expired one, not a never-expiring replacement');
    }

    public function testExpiredRefreshlessLoginSendsNoRequestAtAll(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode(['client_id' => 'cid2', 'registration_access_token' => 'rat2'])),
            new Response(200, [], (string) json_encode(['access_token' => 'guessed', 'expires_in' => 3600])),
        ], $history), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->storeEntry('Z1', time() - 10));

        foreach ([
            fn () => $ocr->getValidAuth('https://z/mcp', 'https://as/token'),
            fn () => $ocr->validAuthFor('https://z/mcp'),
        ] as $call) {
            $caught = null;
            try {
                $call();
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, 'an expired refresh-less entry must throw');
            $this->assertStringContainsString('mcp auth login', $caught->getMessage());
        }

        $this->assertSame([], $history, 'no grant is guessed: neither a registration update nor a client_credentials token request may be sent');
    }

    public function testAFailedRefreshLeavesTheStoredEntryUntouched(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(400, [], (string) json_encode(['error' => 'invalid_grant'])),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->storeEntry('Z1', time() - 10, 'rZ1'));
        $before = (string) file_get_contents($this->authFilePath);

        // The throw is recorded and asserted AFTER the try: a fail() inside it
        // would be a RuntimeException-shaped AssertionFailedError this catch eats.
        $threw = false;
        try {
            $ocr->getValidAuth('https://z/mcp', 'https://as/token');
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a refused refresh must surface');

        $this->assertSame($before, (string) file_get_contents($this->authFilePath));
    }

    // =========================================================================
    // ISS-093(g): the lock spans read-check-refresh-save, not just the save
    // =========================================================================

    public function testTheRefreshReReadsTheFileUnderTheLockAndServesAPeerRenewalWithoutDialing(): void
    {
        // The cross-process race simulated deterministically: the FILE carries
        // a peer's renewal while this object's memo still carries the row from
        // before it, signature-matched so loadAuth() serves the stale memo.
        // The old sequence would have dialed the endpoint with a token the
        // peer had already rotated and then clobbered the peer's row on save;
        // the locked double-check must find the fresh row first.
        $history = [];
        $ocr = new OAuthClientRegistration(
            $this->clientRecording([$this->tokenResponse('loser-access', 'loser-refresh')], $history),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://race/mcp', $this->storeEntry('peer-access', time() + 7200, 'peer-refresh'));

        $cache = new \ReflectionProperty(OAuthClientRegistration::class, 'authCache');
        $signature = new \ReflectionMethod(OAuthClientRegistration::class, 'fileSignature');
        $cacheSignature = new \ReflectionProperty(OAuthClientRegistration::class, 'authCacheSignature');
        $cache->setValue($ocr, ['https://race/mcp' => $this->storeEntry('old-access', time() - 10, 'old-refresh')]);
        $cacheSignature->setValue($ocr, $signature->invoke($ocr));

        $result = $ocr->getValidAuth('https://race/mcp', 'https://as/token');

        $this->assertNotNull($result);
        $this->assertSame('peer-access', $result->accessToken, 'the peer-renewed row is served as-is');
        $this->assertSame([], $history, 'the double-check must skip the network entirely');
        $this->assertSame(
            'peer-access',
            $this->onDisk()['https://race/mcp']['accessToken'],
            'and no write may clobber the peer row',
        );
    }

    public function testARenewalRunsInsideTheLockedPassAndPublishesToTheFile(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            $this->tokenResponse('renewed-access', 'renewed-refresh'),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://g/mcp', $this->storeEntry('g-one', time() - 10, 'g-refresh'));
        $ocr->saveAuth('https://other/mcp', $this->storeEntry('other-one', time() + 7200, 'other-refresh'));

        $result = $ocr->getValidAuth('https://g/mcp', 'https://as/token');

        $this->assertNotNull($result);
        $this->assertSame('renewed-access', $result->accessToken);
        $disk = $this->onDisk();
        $this->assertSame('renewed-access', $disk['https://g/mcp']['accessToken']);
        $this->assertSame('renewed-refresh', $disk['https://g/mcp']['refreshToken']);
        $this->assertSame(
            'other-one',
            $disk['https://other/mcp']['accessToken'],
            'the locked refresh-save carries untouched rows through',
        );
    }

    // =========================================================================
    // MCP-8: expires_in is optional (RFC 6749 §5.1) — unknown expiry, not a throw
    // =========================================================================

    public function testFetchTokenAcceptsAResponseWithoutExpiresIn(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode(['access_token' => 'cc-token'])),
        ]), $this->authFilePath);

        $token = $ocr->fetchToken('https://as/token', 'cid', 'sec');

        $this->assertSame('cc-token', $token['accessToken']);
        $this->assertNull($token['expiresIn'], 'an omitted expires_in is an unknown lifetime');
        $this->assertSame('', $token['refreshToken']);
    }

    public function testARefreshWithoutExpiresInIsStoredWithUnknownExpiry(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode(['access_token' => 'rotated', 'refresh_token' => 'rt2'])),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->storeEntry('Z1', time() - 10, 'rt1'));

        $served = $ocr->getValidAuth('https://z/mcp', 'https://as/token');

        $this->assertSame('rotated', $served?->accessToken);
        $this->assertNull($served->expiresAt, 'time() + null would have stored "expired now"');
        $this->assertNull($this->onDisk()['https://z/mcp']['expiresAt']);
        $this->assertSame('rt2', $this->onDisk()['https://z/mcp']['refreshToken']);
    }

    public function testTokenResponsesStillRequireAnAccessTokenAndANumericExpiry(): void
    {
        foreach (['{"expires_in":10}', '{"access_token":""}', '{"access_token":"a","expires_in":"soon"}'] as $body) {
            $ocr = new OAuthClientRegistration($this->clientAnswering([new Response(200, [], $body)]), $this->authFilePath);

            $caught = null;
            try {
                $ocr->fetchToken('https://as/token', 'cid', '');
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, 'must reject: ' . $body);
            $this->assertStringContainsString('Token response', $caught->getMessage());
        }
    }

    public function testExpiresAtForKeepsAnUnknownExpiryUnknown(): void
    {
        $this->assertNull(OAuthClientRegistration::expiresAtFor(null));
        $this->assertSame(1060, OAuthClientRegistration::expiresAtFor(60, 1000));
    }

    // =========================================================================
    // MCP-8: RFC 7592 registration updates go to registration_client_uri
    // =========================================================================

    public function testRegisterClientCapturesTheRegistrationClientUri(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid',
                'registration_access_token' => 'rat',
                'registration_client_uri' => 'https://as/register/cid',
            ])),
            new Response(201, [], (string) json_encode(['client_id' => 'cid', 'registration_access_token' => 'rat'])),
        ]), $this->authFilePath);

        $this->assertSame('https://as/register/cid', $ocr->registerClient('https://as/register', 'n')['registrationClientUri']);
        $this->assertSame('', $ocr->registerClient('https://as/register', 'n')['registrationClientUri'], 'a server without RFC 7592 management yields no URI');
    }

    // =========================================================================
    // MCP-10: RFC 7591 §3.1 — the metadata is the request body, not an envelope
    // =========================================================================

    public function testRegisterClientSendsTheMetadataAtTheTopLevelOfTheBody(): void
    {
        $history = [];
        // A spec-following registration endpoint: it reads redirect_uris from
        // the top level and refuses the request when it finds none there.
        $endpoint = static function (\Psr\Http\Message\RequestInterface $request): Response {
            $body = json_decode((string) $request->getBody(), true);
            if (!\is_array($body) || !\is_array($body['redirect_uris'] ?? null)) {
                return new Response(400, [], (string) json_encode(['error' => 'invalid_redirect_uri']));
            }

            return new Response(201, [], (string) json_encode(['client_id' => 'cid-7591']));
        };
        $ocr = new OAuthClientRegistration($this->clientRecording([$endpoint], $history), $this->authFilePath);

        $registered = $ocr->registerClient('https://as/register', 'candy-code/as', ['read', 'write'], ['http://127.0.0.1:4567/callback']);

        $this->assertSame('cid-7591', $registered['clientId']);
        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertSame(['http://127.0.0.1:4567/callback'], $body['redirect_uris']);
        $this->assertSame('candy-code/as', $body['client_name']);
        $this->assertSame('read write', $body['scope']);
        $this->assertSame(
            ['authorization_code', 'refresh_token', 'client_credentials'],
            $body['grant_types'],
            'RFC 7591 §2: the refresh_token grant is registered, not merely used — see testRegistrationAdvertisesTheRefreshTokenGrant'
        );
        $this->assertArrayNotHasKey('client_metadata', $body, 'no envelope: RFC 7591 metadata members are the body itself');
    }

    public function testRegisterClientAcceptsAResponseWithoutRfc7592ManagementFields(): void
    {
        // RFC 7591 §3.2.1 requires only client_id; the registration access
        // token belongs to RFC 7592, which a server may not implement.
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode(['client_id' => 'cid-public'])),
        ]), $this->authFilePath);

        $this->assertSame(
            ['clientId' => 'cid-public', 'clientSecret' => '', 'clientSecretExpiresAt' => null, 'registrationAccessToken' => '', 'registrationClientUri' => ''],
            $ocr->registerClient('https://as/register', 'n'),
        );
    }

    public function testRegisterClientStillReadsTheFullResponseShape(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid-full',
                'client_secret' => 'sec-full',
                'client_secret_expires_at' => 1_800_000_000,
                'registration_access_token' => 'rat-full',
                'registration_client_uri' => 'https://as/register/cid-full',
            ])),
        ]), $this->authFilePath);

        $this->assertSame(
            ['clientId' => 'cid-full', 'clientSecret' => 'sec-full', 'clientSecretExpiresAt' => 1_800_000_000, 'registrationAccessToken' => 'rat-full', 'registrationClientUri' => 'https://as/register/cid-full'],
            $ocr->registerClient('https://as/register', 'n'),
        );
    }

    public function testRegisterClientRefusesAResponseWithoutClientId(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode(['registration_access_token' => 'rat'])),
        ]), $this->authFilePath);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('client_id');
        $ocr->registerClient('https://as/register', 'n');
    }

    // =========================================================================
    // STEP-12: DCR response-field coverage (audit 017/022/030/031/032)
    // =========================================================================

    public function testRegisterClientCarriesTheSecretExpiryAndKeepsZeroMeaningNonExpiring(): void
    {
        $expiring = $this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid', 'client_secret' => 'sec', 'client_secret_expires_at' => 1_800_000_000,
            ])),
        ]);
        $nonExpiring = $this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid', 'client_secret' => 'sec', 'client_secret_expires_at' => 0,
            ])),
        ]);
        $unrecorded = $this->clientAnswering([
            new Response(201, [], (string) json_encode(['client_id' => 'cid', 'client_secret' => 'sec'])),
        ]);

        $this->assertSame(
            1_800_000_000,
            (new OAuthClientRegistration($expiring, $this->authFilePath))->registerClient('https://as/register', 'n')['clientSecretExpiresAt'],
        );
        $this->assertSame(
            0,
            (new OAuthClientRegistration($nonExpiring, $this->authFilePath))->registerClient('https://as/register', 'n')['clientSecretExpiresAt'],
            'RFC 7591 §3.2.1: 0 is the promise that the secret never expires, not an absent answer',
        );
        $this->assertNull(
            (new OAuthClientRegistration($unrecorded, $this->authFilePath))->registerClient('https://as/register', 'n')['clientSecretExpiresAt'],
            'no field means nothing recorded, which is a different answer from 0',
        );
    }

    public function testRegisterClientRefusesANonNumericSecretExpiry(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid', 'client_secret' => 'sec', 'client_secret_expires_at' => 'soon',
            ])),
        ]), $this->authFilePath);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('client_secret_expires_at');
        $ocr->registerClient('https://as/register', 'n');
    }

    public function testRegisterClientRefusesACredentialMemberThatIsNotAString(): void
    {
        // Absent stays legal — that is the RFC 7592 arm a server may not run,
        // pinned above. A member that IS there with the wrong type is a server
        // saying something this client cannot honour, and coercing it to ''
        // loses an issued credential in silence: the login then dies one
        // endpoint later with an error naming nothing.
        foreach (['client_secret', 'registration_access_token', 'registration_client_uri'] as $field) {
            $ocr = new OAuthClientRegistration($this->clientAnswering([
                new Response(201, [], (string) json_encode(['client_id' => 'cid', $field => ['not', 'a', 'string']])),
            ]), $this->authFilePath);

            $caught = null;
            try {
                $ocr->registerClient('https://as/register', 'n');
            } catch (\RuntimeException $e) {
                $caught = $e;
            }
            $this->assertNotNull($caught, "a non-string {$field} must be refused, not stored as ''");
            $this->assertStringContainsString($field, $caught->getMessage(), 'the refusal names the member that is wrong');
        }
    }

    public function testAPublicClientCarriesNoSecretIntoTheStore(): void
    {
        // `token_endpoint_auth_method: none` is the issuer's verdict that this
        // client authenticates with nothing. A secret issued beside it belongs
        // to no request this class can perform, so it never reaches the file.
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid-pub',
                'client_secret' => 'sec-never-used',
                'client_secret_expires_at' => 1_800_000_000,
                'token_endpoint_auth_method' => 'none',
            ])),
        ]), $this->authFilePath);

        $registered = $ocr->registerClient('https://as/register', 'n');

        $this->assertSame('', $registered['clientSecret'], 'a public client is handed no secret to store');
        $this->assertNull($registered['clientSecretExpiresAt'], 'nor an expiry for a secret it does not carry');

        $ocr->saveAuth('https://pub/mcp', new AuthEntry(
            clientId: $registered['clientId'],
            clientSecret: $registered['clientSecret'],
            registrationAccessToken: $registered['registrationAccessToken'],
            accessToken: 'at-pub',
            refreshToken: '',
            expiresAt: time() + 60,
            clientSecretExpiresAt: $registered['clientSecretExpiresAt'],
        ));

        $this->assertSame('', $this->onDisk()['https://pub/mcp']['clientSecret'], 'the refusal reaches the file, not just the return value');
        $this->assertNull($this->onDisk()['https://pub/mcp']['clientSecretExpiresAt']);
    }

    public function testAConfidentialClientStillCarriesItsSecret(): void
    {
        // The other arm of the same read: the method this class registers for
        // is echoed back unchanged, so nothing is dropped.
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(201, [], (string) json_encode([
                'client_id' => 'cid', 'client_secret' => 'sec', 'token_endpoint_auth_method' => 'client_secret_basic',
            ])),
        ]), $this->authFilePath);

        $this->assertSame('sec', $ocr->registerClient('https://as/register', 'n')['clientSecret']);
    }

    public function testRegistrationAdvertisesTheRefreshTokenGrant(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(201, [], (string) json_encode(['client_id' => 'cid'])),
        ], $history), $this->authFilePath);

        $ocr->registerClient('https://as/register', 'n');

        $body = json_decode((string) $history[0]['request']->getBody(), true);
        $this->assertContains(
            'refresh_token',
            $body['grant_types'],
            'validAuth() renews through the refresh_token grant; a server that gates refresh-token issuance on the registered grant list withholds it from a client that never declared it, and the login then expires into the "re-run login" throw'
        );
    }

    public function testFetchTokenPostsTheClientCredentialsInTheFormBody(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode(['access_token' => 'at-cc'])),
        ], $history), $this->authFilePath);

        $ocr->fetchToken('https://as/token', 'cid', 'sec', ['read']);

        $request = $history[0]['request'];
        parse_str((string) $request->getBody(), $form);
        $this->assertSame(
            ['grant_type' => 'client_credentials', 'client_id' => 'cid', 'client_secret' => 'sec', 'scope' => 'read'],
            $form,
            'the credentials ride the POST body — the posture the class doc-block names, until now unproved by any test',
        );
        $this->assertFalse($request->hasHeader('Authorization'), 'no Basic header: the class keeps the body posture rather than the advertised method');
    }

    public function testRefreshTokenPostsTheClientCredentialsInTheFormBody(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode(['access_token' => 'at-rt'])),
        ], $history), $this->authFilePath);

        $ocr->refreshToken('https://as/token', 'cid', 'sec', 'rt-one');

        $request = $history[0]['request'];
        parse_str((string) $request->getBody(), $form);
        $this->assertSame(
            ['grant_type' => 'refresh_token', 'client_id' => 'cid', 'refresh_token' => 'rt-one', 'client_secret' => 'sec'],
            $form,
        );
        $this->assertFalse($request->hasHeader('Authorization'));
    }

    public function testAPublicClientSendsNoSecretOnTheRefreshGrant(): void
    {
        // What the 022 refusal buys downstream: an entry with no secret posts
        // no secret, and the grant still carries the client id it has.
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode(['access_token' => 'at-pub'])),
        ], $history), $this->authFilePath);

        $ocr->refreshToken('https://as/token', 'cid-pub', '', 'rt-pub');

        parse_str((string) $history[0]['request']->getBody(), $form);
        $this->assertArrayNotHasKey('client_secret', $form, 'an empty secret is absent from the form, not posted as empty');
        $this->assertSame('cid-pub', $form['client_id']);
    }

    public function testTheSecretExpiryRoundTripsThroughTheAuthFile(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);
        $ocr->saveAuth('https://e/mcp', new AuthEntry(
            clientId: 'cid',
            clientSecret: 'sec',
            registrationAccessToken: '',
            accessToken: 'at',
            refreshToken: '',
            expiresAt: time() + 60,
            clientSecretExpiresAt: 0,
        ));

        $this->assertSame(0, $this->onDisk()['https://e/mcp']['clientSecretExpiresAt'], '0 is written as 0, never collapsed into null');
        $this->assertSame(0, $ocr->loadAuth()['https://e/mcp']->clientSecretExpiresAt);

        $reader = new OAuthClientRegistration(null, $this->authFilePath);
        $this->assertSame(0, $reader->loadAuth()['https://e/mcp']->clientSecretExpiresAt, 'a fresh process reads the same promise back');
    }

    public function testALegacyRowWithoutTheSecretExpiryKeyLoadsAsUnrecorded(): void
    {
        file_put_contents($this->authFilePath, (string) json_encode(['https://old2/mcp' => [
            'clientId' => 'c', 'clientSecret' => 'sec', 'registrationAccessToken' => 'r', 'accessToken' => 'a',
            'refreshToken' => '', 'expiresAt' => null, 'scopes' => [], 'tokenUrl' => '', 'registrationUrl' => '',
            'registrationClientUri' => '', 'redirectUri' => '',
        ]]));

        $entry = (new OAuthClientRegistration(null, $this->authFilePath))->loadAuth()['https://old2/mcp'];

        $this->assertNull($entry->clientSecretExpiresAt, 'the twelfth key is absent on a row written before it existed: unknown, not zero');
        $this->assertSame('sec', $entry->clientSecret, 'and the row itself keeps working');
    }

    public function testAGarbageSecretExpiryOnDiskReadsAsUnrecorded(): void
    {
        file_put_contents($this->authFilePath, (string) json_encode(['https://g/mcp' => [
            'clientId' => 'c', 'clientSecret' => 'sec', 'registrationAccessToken' => '', 'accessToken' => 'a',
            'refreshToken' => '', 'expiresAt' => null, 'scopes' => [], 'tokenUrl' => '', 'registrationUrl' => '',
            'registrationClientUri' => '', 'redirectUri' => '', 'clientSecretExpiresAt' => 'next tuesday',
        ]]));

        $entry = (new OAuthClientRegistration(null, $this->authFilePath))->loadAuth()['https://g/mcp'];

        $this->assertNull($entry->clientSecretExpiresAt, 'a hand-edited value is "nothing recorded", never (int) "next tuesday" = 0 = non-expiring');
    }

    public function testTheSecretExpirySurvivesARefresh(): void
    {
        // entryFromRefresh rebuilds the row off the wire reply; the secret and
        // its expiry are identity, not token fields, and must carry through —
        // otherwise the promise dies exactly when the login is kept alive.
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode([
                'access_token' => 'rot-secret-access', 'refresh_token' => 'rt2', 'expires_in' => 3600,
            ])),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://r/mcp', new AuthEntry(
            clientId: 'cid',
            clientSecret: 'sec',
            registrationAccessToken: 'rat',
            accessToken: 'stale-access',
            refreshToken: 'rt',
            expiresAt: time() - 10,
            tokenUrl: 'https://as/token',
            clientSecretExpiresAt: 1_800_000_000,
        ));

        $served = $ocr->validAuth('https://r/mcp', 'https://as/token');

        $this->assertSame('rot-secret-access', $served?->accessToken);
        $this->assertSame(1_800_000_000, $served?->clientSecretExpiresAt);
        $this->assertSame(1_800_000_000, $this->onDisk()['https://r/mcp']['clientSecretExpiresAt'], 'and the renewed row still carries it on disk');
    }

    public function testARotatedSecretReReadsItsExpiry(): void
    {
        // RFC 7591 §3.2.1 ships client_secret_expires_at WITH the secret, so an
        // RFC 7592 rotation that answers with a new secret and no expiry has
        // withdrawn the old promise: the row cannot keep it for a credential
        // that no longer exists.
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode([
                'client_id' => 'cid', 'client_secret' => 'sec-2',
            ])),
        ], $history), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', new AuthEntry(
            clientId: 'cid',
            clientSecret: 'sec-1',
            registrationAccessToken: 'rat',
            accessToken: 'live',
            refreshToken: 'rt',
            expiresAt: time() + 3600,
            registrationClientUri: 'https://as/register/cid',
            clientSecretExpiresAt: 1_800_000_000,
        ));

        $updated = $ocr->updateRegistration('https://z/mcp', ['client_name' => 'x']);

        $this->assertSame('sec-2', $updated->clientSecret);
        $this->assertNull($updated->clientSecretExpiresAt, 'a rotated secret with no expiry answer is an unknown expiry, not the superseded date');
        $this->assertNull($this->onDisk()['https://z/mcp']['clientSecretExpiresAt']);
    }

    public function testAnUpdateThatSettlesTheClientPublicCarriesNoSecretOntoTheRow(): void
    {
        // The registration site's refusal (row 022) at the OTHER store site:
        // an RFC 7592 reply settles `token_endpoint_auth_method: none` while
        // rotating a secret, which is the server declaring this client public.
        // The rotated secret belongs to no method this class can perform, so
        // neither it nor the expiry that travels with it reaches the row.
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode([
                'client_id' => 'cid',
                'client_secret' => 'sec-rotated',
                'client_secret_expires_at' => 1_900_000_000,
                'token_endpoint_auth_method' => 'none',
            ])),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', new AuthEntry(
            clientId: 'cid',
            clientSecret: 'sec-1',
            registrationAccessToken: 'rat',
            accessToken: 'live',
            refreshToken: 'rt',
            expiresAt: time() + 3600,
            registrationClientUri: 'https://as/register/cid',
            clientSecretExpiresAt: 1_800_000_000,
        ));

        $updated = $ocr->updateRegistration('https://z/mcp', ['client_name' => 'x']);

        $this->assertSame('', $updated->clientSecret, 'a verdict of none stores no rotated secret');
        $this->assertNull($updated->clientSecretExpiresAt, 'nor an expiry for a secret it does not carry');
        $this->assertSame('', $this->onDisk()['https://z/mcp']['clientSecret'], 'the refusal reaches the file, not just the return value');
        $this->assertNull($this->onDisk()['https://z/mcp']['clientSecretExpiresAt']);
        $this->assertSame('live', $this->onDisk()['https://z/mcp']['accessToken'], 'and the verdict touches only the credential fields');
    }

    public function testAnUpdateWithNoAuthMethodVerdictStillRotatesItsSecret(): void
    {
        // The other arm of the same read: a reply that names no
        // `token_endpoint_auth_method` withdraws no verdict, so the rotation
        // and its expiry are stored exactly as before.
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode([
                'client_id' => 'cid',
                'client_secret' => 'sec-rotated',
                'client_secret_expires_at' => 1_900_000_000,
            ])),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', new AuthEntry(
            clientId: 'cid',
            clientSecret: 'sec-1',
            registrationAccessToken: 'rat',
            accessToken: 'live',
            refreshToken: 'rt',
            expiresAt: time() + 3600,
            registrationClientUri: 'https://as/register/cid',
            clientSecretExpiresAt: 1_800_000_000,
        ));

        $updated = $ocr->updateRegistration('https://z/mcp', ['client_name' => 'x']);

        $this->assertSame('sec-rotated', $updated->clientSecret);
        $this->assertSame(1_900_000_000, $updated->clientSecretExpiresAt);
    }

    public function testTheLoginCarriesTheRegisteredSecretExpiryOntoTheRow(): void
    {
        // The in-lib writer: OAuthLoopbackFlow builds the row from
        // registerClient()'s return, so the expiry has to be threaded there —
        // a field no writer writes is a field that never reaches the file.
        // Source-scanned in the OAuthSyncHttpDesignPinTest idiom; the value
        // itself is pinned on the store round-trip above.
        $source = (string) file_get_contents(__DIR__ . '/../src/OAuthLoopbackFlow.php');

        $this->assertStringContainsString(
            'clientSecretExpiresAt: $registered[\'clientSecretExpiresAt\'],',
            $source,
            'the login persists the secret expiry its registration was answered with',
        );
    }

    public function testUpdateRegistrationPutsTheFullMetadataToTheClientUri(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([
            new Response(200, [], (string) json_encode([
                'client_id' => 'cid',
                'client_secret' => 'sec-rotated',
                'registration_access_token' => 'rat-rotated',
                'registration_client_uri' => 'https://as/register/cid',
                'client_name' => 'renamed',
            ])),
        ], $history), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->managedEntry());

        $updated = $ocr->updateRegistration('https://z/mcp', ['client_name' => 'renamed', 'redirect_uris' => ['http://127.0.0.1:1/callback']]);

        $this->assertCount(1, $history);
        $request = $history[0]['request'];
        $this->assertSame('PUT', $request->getMethod());
        $this->assertSame('https://as/register/cid', (string) $request->getUri(), 'RFC 7592 updates go to the per-client URI, not the registration endpoint');
        $this->assertSame('Bearer rat', $request->getHeaderLine('Authorization'));
        $this->assertSame(
            ['client_name' => 'renamed', 'redirect_uris' => ['http://127.0.0.1:1/callback'], 'client_id' => 'cid', 'client_secret' => 'sec'],
            json_decode((string) $request->getBody(), true),
            'the body carries the complete metadata plus the client credentials',
        );

        $this->assertSame('sec-rotated', $updated->clientSecret);
        $this->assertSame('rat-rotated', $updated->registrationAccessToken);
        $this->assertSame('live-token', $updated->accessToken, 'an update never touches the tokens');
        $this->assertSame('rat-rotated', $this->onDisk()['https://z/mcp']['registrationAccessToken']);
        $this->assertSame('live-token', $this->onDisk()['https://z/mcp']['accessToken']);
    }

    public function testUpdateRegistrationWithoutAClientUriSendsNothing(): void
    {
        $history = [];
        $ocr = new OAuthClientRegistration($this->clientRecording([], $history), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->storeEntry('Z1', time() + 3600));

        $caught = null;
        try {
            $ocr->updateRegistration('https://z/mcp', ['client_name' => 'x']);
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'no registration_client_uri means no RFC 7592 update');
        $this->assertStringContainsString('registration_client_uri', $caught->getMessage());

        $this->assertSame([], $history);
    }

    public function testUpdateRegistrationNamingAnotherClientStoresNothing(): void
    {
        $ocr = new OAuthClientRegistration($this->clientAnswering([
            new Response(200, [], (string) json_encode(['client_id' => 'someone-else', 'registration_access_token' => 'x'])),
        ]), $this->authFilePath);
        $ocr->saveAuth('https://z/mcp', $this->managedEntry());
        $before = (string) file_get_contents($this->authFilePath);

        // The throw is recorded and asserted AFTER the try: a fail() inside it
        // would be a RuntimeException-shaped AssertionFailedError this catch eats.
        $threw = false;
        try {
            $ocr->updateRegistration('https://z/mcp', ['client_name' => 'x']);
        } catch (\RuntimeException) {
            $threw = true;
        }
        $this->assertTrue($threw, 'a reply for another client id must be refused');

        $this->assertSame($before, (string) file_get_contents($this->authFilePath));
    }

    public function testALegacyRowWithoutRegistrationClientUriStillLoads(): void
    {
        file_put_contents($this->authFilePath, (string) json_encode(['https://old/mcp' => [
            'clientId' => 'c', 'clientSecret' => '', 'registrationAccessToken' => 'r', 'accessToken' => 'a',
            'refreshToken' => '', 'expiresAt' => null, 'scopes' => [], 'tokenUrl' => '', 'registrationUrl' => '',
        ]]));

        $entry = (new OAuthClientRegistration(null, $this->authFilePath))->loadAuth()['https://old/mcp'];

        $this->assertSame('', $entry->registrationClientUri);
        $this->assertSame('a', $entry->accessToken);
    }

    // =========================================================================
    // clearCache Tests
    // =========================================================================

    public function testClearCacheForcesReloadFromDisk(): void
    {
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $entry = new AuthEntry(
            clientId: 'c',
            clientSecret: '',
            registrationAccessToken: '',
            accessToken: '',
            refreshToken: '',
            expiresAt: time() + 3600,
            scopes: [],
        );

        $ocr->saveAuth('https://example.com/mcp', $entry);
        $ocr->clearCache();

        $data = $ocr->loadAuth();
        $this->assertArrayHasKey('https://example.com/mcp', $data);
    }

    // =========================================================================
    // E695: validAuthFor + persisted endpoints
    // =========================================================================

    public function testValidAuthForReturnsNullForUnknownServer(): void
    {
        $ocr = new OAuthClientRegistration(new Client(), $this->authFilePath);
        $this->assertNull($ocr->validAuthFor('https://never-registered.example.com/mcp'));
    }

    public function testValidAuthForServesFreshEntryWithoutTouchingTheNetwork(): void
    {
        // Empty MockHandler queue: ANY token-endpoint request trips
        // \OutOfBoundsException — the absence-of-network proof.
        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://fresh.example.com/mcp', new AuthEntry(
            clientId: 'c1',
            clientSecret: 's1',
            registrationAccessToken: 'r1',
            accessToken: 'fresh-access',
            refreshToken: 'rt1',
            expiresAt: time() + 3600,
            tokenUrl: 'https://fresh.example.com/token',
            registrationUrl: 'https://fresh.example.com/register',
        ));

        $entry = $ocr->validAuthFor('https://fresh.example.com/mcp');

        $this->assertNotNull($entry);
        $this->assertSame('fresh-access', $entry->accessToken);
    }

    public function testValidAuthForRefreshesExpiredEntryUsingPersistedEndpoints(): void
    {
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => 'rotated-access',
            'refresh_token' => 'rotated-refresh',
            'expires_in' => 3600,
        ]))]);
        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create($mock)]),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://rot.example.com/mcp', new AuthEntry(
            clientId: 'c2',
            clientSecret: 's2',
            registrationAccessToken: 'r2',
            accessToken: 'stale-access',
            refreshToken: 'old-refresh',
            expiresAt: time() - 10,
            tokenUrl: 'https://rot.example.com/token',
            registrationUrl: 'https://rot.example.com/register',
        ));

        $entry = $ocr->validAuthFor('https://rot.example.com/mcp');

        $this->assertSame('rotated-access', $entry->accessToken);
        $this->assertSame('https://rot.example.com/token', (string) $mock->getLastRequest()->getUri());

        $reloaded = (new OAuthClientRegistration(new Client(), $this->authFilePath))->loadAuth();
        $this->assertSame('rotated-access', $reloaded['https://rot.example.com/mcp']->accessToken);
        $this->assertSame('https://rot.example.com/token', $reloaded['https://rot.example.com/mcp']->tokenUrl);
    }

    public function testValidAuthForServesLegacyRowWithoutEndpointsAsIs(): void
    {
        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://legacy.example.com/mcp', new AuthEntry(
            clientId: 'c3',
            clientSecret: '',
            registrationAccessToken: 'r3',
            accessToken: 'legacy-access',
            refreshToken: '',
            expiresAt: time() - 10,
        ));

        $entry = $ocr->validAuthFor('https://legacy.example.com/mcp');

        $this->assertSame('legacy-access', $entry->accessToken);
    }

    public function testAuthEntryPersistsEndpointsThroughSaveAndLoad(): void
    {
        $ocr = new OAuthClientRegistration(new Client(), $this->authFilePath);
        $ocr->saveAuth('https://roundtrip.example.com/mcp', new AuthEntry(
            clientId: 'c4',
            clientSecret: 's4',
            registrationAccessToken: 'r4',
            accessToken: 'a4',
            refreshToken: 'rt4',
            expiresAt: null,
            tokenUrl: 'https://roundtrip.example.com/token',
            registrationUrl: 'https://roundtrip.example.com/reg',
        ));

        $reloaded = (new OAuthClientRegistration(new Client(), $this->authFilePath))->loadAuth();

        $this->assertSame('https://roundtrip.example.com/token', $reloaded['https://roundtrip.example.com/mcp']->tokenUrl);
        $this->assertSame('https://roundtrip.example.com/reg', $reloaded['https://roundtrip.example.com/mcp']->registrationUrl);
    }

    // =========================================================================
    // C-MCP-4.c: validAuthFor callback-binding verdict
    // =========================================================================

    /**
     * The stored binding is the authority: a live token earned under one
     * loopback callback must not answer a flow that declared another —
     * the authorization server still remembers the registered binding, and
     * handing the grant to a flow whose completion would land on a
     * un-listened port strands it. The mock queue is empty, so the refusal
     * is also proven network-free.
     */
    public function testValidAuthForRefusesALiveEntryBoundToADifferentCallback(): void
    {
        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://bound.example.com/mcp', new AuthEntry(
            clientId: 'c5',
            clientSecret: 's5',
            registrationAccessToken: 'r5',
            accessToken: 'bound-access',
            refreshToken: 'rt5',
            expiresAt: time() + 3600,
            tokenUrl: 'https://bound.example.com/token',
            registrationUrl: 'https://bound.example.com/register',
            redirectUri: 'http://127.0.0.1:41239/callback',
        ));
        $ocr->clearCache();

        self::assertNull(
            $ocr->validAuthFor('https://bound.example.com/mcp', 'http://127.0.0.1:52000/callback'),
            'a flow presenting a different binding than the stored grant is answered with nothing (stored value is authority)',
        );
        self::assertSame(
            'bound-access',
            $ocr->validAuthFor('https://bound.example.com/mcp', 'http://127.0.0.1:41239/callback')?->accessToken,
            'the byte-identical binding passes; this is the same exact-string comparison the exchange already applies',
        );
        self::assertSame(
            'bound-access',
            $ocr->validAuthFor('https://bound.example.com/mcp')?->accessToken,
            'a caller with no flow (the per-request attach path) sees the entry exactly as it did before C-MCP-4.c',
        );
    }

    /**
     * The chosen migration for rows that persisted no binding: an undeclared
     * binding constrains nothing. This covers both shapes that exist on real
     * disks — every `mcp auth add` row (client_credentials never had a
     * callback to declare), and — via the next test — login rows written
     * before this field existed.
     */
    public function testValidAuthForServesAnUnboundRowToAnyFlowBinding(): void
    {
        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://addrow.example.com/mcp', new AuthEntry(
            clientId: 'c6',
            clientSecret: 's6',
            registrationAccessToken: 'r6',
            accessToken: 'add-access',
            refreshToken: 'rt6',
            expiresAt: time() + 3600,
            tokenUrl: 'https://addrow.example.com/token',
            registrationUrl: 'https://addrow.example.com/register',
        ));
        $ocr->clearCache();

        $entry = $ocr->validAuthFor('https://addrow.example.com/mcp', 'http://127.0.0.1:41239/callback');

        self::assertNotNull($entry, 'a row that declared no binding constrains no flow; re-login is what declares one');
        self::assertSame('add-access', $entry->accessToken);
        self::assertSame('', $entry->redirectUri, 'serving does not invent a binding onto the row');
    }

    /**
     * Graceful migration pinned ON DISK: the 10-key row a pre-C-MCP-4.c
     * build wrote lacks the key entirely — fromArray must load '' and the
     * entry must keep working exactly as it did (the same contract
     * registrationClientUri shipped with).
     */
    public function testALegacyOnDiskRowWithoutTheBindingKeyStillLoadsAndPassesAnyFlow(): void
    {
        file_put_contents($this->authFilePath, (string) json_encode(['https://pre-binding.example.com/mcp' => [
            'clientId' => 'c7', 'clientSecret' => '', 'registrationAccessToken' => 'r7', 'accessToken' => 'pre-binding-access',
            'refreshToken' => '', 'expiresAt' => null, 'scopes' => [], 'tokenUrl' => '', 'registrationUrl' => '',
            'registrationClientUri' => '',
        ]]));

        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create(new MockHandler([]))]),
            $this->authFilePath,
        );

        $loaded = $ocr->loadAuth()['https://pre-binding.example.com/mcp'];
        self::assertSame('', $loaded->redirectUri, 'the absent key loads as unbound, never as a notice-worthy gap');

        $served = $ocr->validAuthFor('https://pre-binding.example.com/mcp', 'http://127.0.0.1:4711/callback');
        self::assertNotNull($served, 'an entry persisted before this change must still work for a live flow');
        self::assertSame('pre-binding-access', $served->accessToken);
    }

    /**
     * A rotated token rides a NEW AuthEntry built by entryFromRefresh — the
     * binding must carry through the refresh and its locked save, or the
     * grant would silently unbind itself exactly when it is being kept alive.
     */
    public function testTheCallbackBindingSurvivesARefresh(): void
    {
        $mock = new MockHandler([new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'access_token' => 'rotated-bound-access',
            'refresh_token' => 'rotated-rt',
            'expires_in' => 3600,
        ]))]);
        $ocr = new OAuthClientRegistration(
            new Client(['handler' => HandlerStack::create($mock)]),
            $this->authFilePath,
        );
        $ocr->saveAuth('https://rot-bind.example.com/mcp', new AuthEntry(
            clientId: 'c8',
            clientSecret: 's8',
            registrationAccessToken: 'r8',
            accessToken: 'stale-bound-access',
            refreshToken: 'rt8',
            expiresAt: time() - 10,
            tokenUrl: 'https://rot-bind.example.com/token',
            registrationUrl: 'https://rot-bind.example.com/register',
            redirectUri: 'http://127.0.0.1:40400/callback',
        ));
        $ocr->clearCache();

        $served = $ocr->validAuthFor('https://rot-bind.example.com/mcp', 'http://127.0.0.1:40400/callback');

        self::assertSame('rotated-bound-access', $served?->accessToken);
        self::assertSame('http://127.0.0.1:40400/callback', $served?->redirectUri, 'the refresh reconstructs the entry; the binding is identity, not a token field');

        $reloaded = (new OAuthClientRegistration(new Client(), $this->authFilePath))->loadAuth();
        self::assertSame(
            'http://127.0.0.1:40400/callback',
            $reloaded['https://rot-bind.example.com/mcp']->redirectUri,
            'and the rotated row still carries it on disk',
        );
    }

    /**
     * r77-rv-la MINOR-1: `mcp auth add` must persist the endpoint URLs on the
     * stored entry. Before this pin the add-arm's `tokenUrl:`/`registrationUrl:`
     * lines could be deleted and every MCP test stayed green (mutation M3b),
     * shipping freshly-added entries that E695 can attach but can never
     * refresh — dead the moment the access token expires.
     *
     * Drives the REAL command: both endpoints arrive as explicit argv so the
     * well-known discovery leg is skipped and the MockHandler answers exactly
     * the register + token posts; the read-back uses a SEPARATE
     * OAuthClientRegistration so the assertion proves the on-disk entry, not
     * the store's in-memory cache.
     */
    // =========================================================================
    // MCP-7: the store is shared between processes — locked merge, atomic write
    // =========================================================================

    /**
     * The audit repro. A long-lived TUI has the store memoized with only Y; a
     * second process (`candy-code mcp auth login x`) adds X; the TUI then
     * refreshes Y. The refresh used to write back the TUI's cached map plus
     * the new Y, erasing X.
     */
    public function testStaleCacheRefreshKeepsAnotherProcessesLogin(): void
    {
        $tui = new OAuthClientRegistration($this->clientAnswering([$this->tokenResponse('Y2', 'rY2')]), $this->authFilePath);
        $tui->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 30, 'rY1'));

        $cli = new OAuthClientRegistration(null, $this->authFilePath);
        $cli->saveAuth('https://x/mcp', $this->storeEntry('X1', time() + 3600));

        $refreshed = $tui->getValidAuth('https://y/mcp', 'https://as/token');
        $this->assertSame('Y2', $refreshed?->accessToken);

        $this->assertSame(['https://y/mcp', 'https://x/mcp'], array_keys($this->onDisk()));
        $this->assertSame('X1', $this->onDisk()['https://x/mcp']['accessToken']);
        $this->assertSame('Y2', $this->onDisk()['https://y/mcp']['accessToken']);
    }

    /**
     * The peer login that arrives WHILE the TUI's refresh is on the wire.
     * ISS-093(g) reshaped how this race resolves: the refresh now holds the
     * sidecar lock across read-check-dial-save, so a lock-respecting peer's
     * `mcp auth login` cannot land between our read and our write at all —
     * it BLOCKS on the lock and merges onto our published row when we
     * release. The old in-process repro dialed from inside the mock handler
     * and saved through the lock from the same thread, which is precisely the
     * nesting the widened lock forbids (flock is per open file description,
     * so the callback would deadlock against its own holder — 5 s timeout,
     * loud, never silent). Driven as the two ordered passes production now
     * forces, through validAuthFor(), the per-request path HttpMcpServer uses:
     * the renewal publishes first, the deferred login lands second, and
     * NEITHER row is lost in either direction.
     */
    public function testLoginLandingDuringTheRefreshRoundTripSurvives(): void
    {
        $seed = new OAuthClientRegistration(null, $this->authFilePath);
        $seed->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 30, 'rY1'));

        $tui = new OAuthClientRegistration($this->clientAnswering([
            $this->tokenResponse('Y2', 'rY2'),
        ]), $this->authFilePath);

        $this->assertSame('Y2', $tui->validAuthFor('https://y/mcp')?->accessToken);

        // The login that was waiting on the lock now proceeds; its own locked
        // merge must carry the TUI's renewed row through untouched.
        $peer = new OAuthClientRegistration(null, $this->authFilePath);
        $peer->saveAuth('https://x/mcp', $this->storeEntry('X1', time() + 3600));

        $this->assertSame('X1', $this->onDisk()['https://x/mcp']['accessToken'] ?? null, 'the deferred login must land');
        $this->assertSame('Y2', $this->onDisk()['https://y/mcp']['accessToken'], 'the refresh write must survive the deferred login');

        // The memo is the merged disk state, not "the TUI's map plus its change".
        $memo = $tui->loadAuth();
        $this->assertSame(['https://y/mcp', 'https://x/mcp'], array_keys($memo));
    }

    public function testDeleteKeepsRowsAnotherProcessWrote(): void
    {
        $tui = new OAuthClientRegistration(null, $this->authFilePath);
        $tui->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 3600));
        $tui->loadAuth();

        (new OAuthClientRegistration(null, $this->authFilePath))
            ->saveAuth('https://x/mcp', $this->storeEntry('X1', time() + 3600));

        $tui->deleteAuth('https://y/mcp');

        $this->assertSame(['https://x/mcp'], array_keys($this->onDisk()));
    }

    public function testLoadAuthSeesAWriteAnotherProcessPublished(): void
    {
        $tui = new OAuthClientRegistration(null, $this->authFilePath);
        $tui->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 3600));
        $this->assertSame(['https://y/mcp'], array_keys($tui->loadAuth()));

        (new OAuthClientRegistration(null, $this->authFilePath))
            ->saveAuth('https://x/mcp', $this->storeEntry('X1', time() + 3600));

        $this->assertSame(['https://y/mcp', 'https://x/mcp'], array_keys($tui->loadAuth()));
    }

    /**
     * Untouched rows are carried through raw, so a field this build does not
     * know (written by a newer one) survives this build's write.
     */
    public function testSaveCarriesOtherRowsThroughVerbatim(): void
    {
        file_put_contents($this->authFilePath, (string) json_encode([
            'https://x/mcp' => ['clientId' => 'cx', 'accessToken' => 'X1', 'futureField' => 'kept'],
        ]));

        (new OAuthClientRegistration(null, $this->authFilePath))
            ->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 3600));

        $this->assertSame(
            ['clientId' => 'cx', 'accessToken' => 'X1', 'futureField' => 'kept'],
            $this->onDisk()['https://x/mcp'],
        );
    }

    /**
     * A file that is not a JSON object used to become the merge base `[]`, so
     * the next save silently replaced every credential in it. The write now
     * refuses and leaves the bytes for the user to repair; the read stays
     * forgiving.
     */
    public function testSaveRefusesToOverwriteAnUnparseableFile(): void
    {
        file_put_contents($this->authFilePath, '{"https://x/mcp": {"accessToken": "X1"');
        $ocr = new OAuthClientRegistration(null, $this->authFilePath);

        $this->assertSame([], $ocr->loadAuth());

        $caught = null;
        try {
            $ocr->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 3600));
        } catch (\RuntimeException $e) {
            $caught = $e;
        }
        $this->assertNotNull($caught, 'a save over an unparseable auth file must refuse');
        $this->assertStringContainsString($this->authFilePath, $caught->getMessage());

        $this->assertSame('{"https://x/mcp": {"accessToken": "X1"', file_get_contents($this->authFilePath));
    }

    public function testDeleteOfAnAbsentServerWritesNothing(): void
    {
        (new OAuthClientRegistration(null, $this->authFilePath))->deleteAuth('https://never/mcp');

        $this->assertFileDoesNotExist($this->authFilePath);
    }

    /**
     * The published file is 0600 even under a permissive umask and even when
     * it replaces a looser pre-existing file — the mode rides the temp inode
     * through rename() instead of being chmod'ed after the bytes land. The lock
     * sidecar is owner-only too.
     */
    public function testWritesPublish0600UnderAPermissiveUmask(): void
    {
        file_put_contents($this->authFilePath, '{}');
        chmod($this->authFilePath, 0644);

        $umask = umask(0);
        try {
            (new OAuthClientRegistration(null, $this->authFilePath))
                ->saveAuth('https://y/mcp', $this->storeEntry('Y1', time() + 3600));
        } finally {
            umask($umask);
        }

        clearstatcache();
        $this->assertSame(0600, fileperms($this->authFilePath) & 0777);
        $this->assertSame(0600, fileperms($this->authFilePath . '.lock') & 0777);
    }

    private function storeEntry(string $token, ?int $expiresAt, string $refreshToken = ''): AuthEntry
    {
        return new AuthEntry('cid', '', 'rat', $token, $refreshToken, $expiresAt, [], 'https://as/token', 'https://as/register');
    }

    private function tokenResponse(string $accessToken, string $refreshToken): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'access_token' => $accessToken,
            'refresh_token' => $refreshToken,
            'expires_in' => 3600,
        ]));
    }

    private function managedEntry(): AuthEntry
    {
        return new AuthEntry(
            clientId: 'cid',
            clientSecret: 'sec',
            registrationAccessToken: 'rat',
            accessToken: 'live-token',
            refreshToken: 'rt',
            expiresAt: time() + 3600,
            tokenUrl: 'https://as/token',
            registrationUrl: 'https://as/register',
            registrationClientUri: 'https://as/register/cid',
        );
    }

    /**
     * @param list<Response|callable> $queue
     * @param array<int, array<string, mixed>> $history
     */
    private function clientRecording(array $queue, array &$history): Client
    {
        $stack = HandlerStack::create(new MockHandler($queue));
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack]);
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
