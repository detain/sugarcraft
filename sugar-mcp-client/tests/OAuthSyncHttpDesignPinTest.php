<?php
declare(strict_types=1);

namespace SugarCraft\McpClient\Tests;

use PHPUnit\Framework\TestCase;

/**
 * sugar-mcp-client-STEP-14 (audit sugar-mcp-client-021): the finding claimed
 * raw-curl HTTP inside this package's registration flow blocks the event
 * loop. Probe at the tip: no raw-curl call ever lived in
 * OAuthClientRegistration.php (empty `git log -S`), the package ships no
 * ReactPHP loop, and every transport is synchronous Guzzle behind an
 * injectable seam — registration is process-startup-only (the in-TUI login
 * runs in a forked child, candy-code McpLoginFork). The seat's chosen arm is
 * the dated design note (OAuthClientRegistration class docblock) plus THIS
 * source-scan pin: the sync curl form never lands on the
 * registration/loopback flow, all egress rides the seams, and the login
 * keeps its sync legs outside the callback wait. Mutating any invariant
 * below turns exactly one test red.
 */
final class OAuthSyncHttpDesignPinTest extends TestCase
{
    public function testTheRawCurlFormNeverLandsOnRegistrationOrTheLoopbackFlow(): void
    {
        foreach (self::oauthSources() as $name => $source) {
            self::assertSame(
                0,
                preg_match('/\bcurl_[a-z_]+\s*\(/', $source),
                "{$name} must not dial over raw curl: the host's fetchOAuthMetadata() owns that one path, egress here rides the injectable Guzzle seam (STEP-14 posture note in OAuthClientRegistration).",
            );
        }
    }

    public function testRegistrationEgressStaysBehindTheInjectableGuzzleSeam(): void
    {
        $source = self::oauthSources()['OAuthClientRegistration.php'];

        self::assertStringContainsString(
            '?Client $httpClient = null',
            $source,
            'the client seam must stay constructor-injectable — the suite is hermetic (zero network egress is the law) precisely because every leg can be mocked here.',
        );
        self::assertSame(
            1,
            substr_count($source, '$this->httpClient->request('),
            'requestJson() is the ONE egress site of this class; a second dial path would escape the seam and the redirect-forcing that protects the refresh token (MCP-4).',
        );
        self::assertSame(
            0,
            preg_match('/\b(fsockopen|stream_socket_client)\s*\(/', $source),
            'no socket escape hatch — the credential legs may reach the network only through the seam above.',
        );
    }

    public function testTheFlowDelegatesAllEgressToTheRegistrationAndFetcherSeams(): void
    {
        $source = self::oauthSources()['OAuthLoopbackFlow.php'];

        self::assertStringNotContainsString(
            'GuzzleHttp',
            $source,
            'the flow owns no HTTP client of its own: registration legs go through the OAuthClientRegistration instance, discovery through the injected metadataFetcher.',
        );
        self::assertStringNotContainsString('new Client(', $source, 'same law phrased at the construction site — a client built inside the flow would be unmockable and break the hermetic-suite rule.');
        self::assertStringContainsString('$this->oauth->registerClient(', $source, 'the delegation pin is not vacuous: the flow really does ride the seam.');
        self::assertStringContainsString('$this->oauth->exchangeAuthorizationCode(', $source, 'and likewise for the code exchange.');
    }

    public function testTheCallbackWaitCarriesNoHttpEgress(): void
    {
        $body = self::methodBody(
            self::oauthSources()['OAuthLoopbackFlow.php'],
            'public function awaitCallback(',
            'private function handleCallback(',
        );

        self::assertStringContainsString(
            'stream_select(',
            $body,
            'the wait is pure socket handling — that is what makes it slice-cancellable (Ctrl+C stays snappy) instead of a blocking dial.',
        );
        self::assertStringNotContainsString(
            '$this->oauth->',
            $body,
            'no sync registration leg may land INSIDE the callback wait: a dial here would stall the loopback listener while the browser round-trip is in flight.',
        );
        self::assertStringNotContainsString('->request(', $body, 'and no HTTP request of any shape rides the wait.');
        self::assertStringNotContainsString('requireFetcher(', $body, 'nor the discovery seam — discovery is settled before the listener binds.');
    }

    public function testTheLoginSequenceKeepsTheSyncLegsOutsideTheCallbackWait(): void
    {
        $body = self::methodBody(
            self::oauthSources()['OAuthLoopbackFlow.php'],
            'public function login(',
            'public static function authorizeUrlFor(',
        );

        $register = strpos($body, '$this->oauth->registerClient(');
        $wait = strpos($body, '$this->awaitCallback(');
        $exchange = strpos($body, '$this->oauth->exchangeAuthorizationCode(');

        self::assertIsInt($register);
        self::assertIsInt($wait);
        self::assertIsInt($exchange);
        self::assertLessThan($wait, $register, 'registration completes BEFORE the listener starts waiting for the human.');
        self::assertGreaterThan($wait, $exchange, 'the code exchange runs only AFTER the callback landed — the sync legs sandwich the wait and never ride it.');
        self::assertSame(
            3,
            substr_count($body, '$this->oauth->'),
            'login() owes exactly three delegated legs (register, exchange, save); a fourth would mean new egress appeared on the interactive path.',
        );
    }

    /**
     * The two OAuth files whose sync-HTTP posture this class pins.
     *
     * @return array<string, string>
     */
    private static function oauthSources(): array
    {
        return [
            'OAuthClientRegistration.php' => (string) file_get_contents(\dirname(__DIR__) . '/src/OAuthClientRegistration.php'),
            'OAuthLoopbackFlow.php' => (string) file_get_contents(\dirname(__DIR__) . '/src/OAuthLoopbackFlow.php'),
        ];
    }

    private static function methodBody(string $source, string $openMarker, string $closeMarker): string
    {
        $start = strpos($source, $openMarker);
        self::assertIsInt($start, "marker {$openMarker} not found — the pin lost its anchor, not its invariant");
        $end = strpos($source, $closeMarker, $start);
        self::assertIsInt($end, "marker {$closeMarker} not found after {$openMarker}");

        return substr($source, $start, $end - $start);
    }
}
