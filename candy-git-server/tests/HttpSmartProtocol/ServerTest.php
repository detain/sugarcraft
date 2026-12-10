<?php

declare(strict_types=1);

namespace SugarCraft\GitServer\Tests\HttpSmartProtocol;

use PHPUnit\Framework\TestCase;
use SugarCraft\GitServer\Config;
use SugarCraft\GitServer\HttpSmartProtocol\Server;
use SugarCraft\GitServer\Repo;
use SugarCraft\GitServer\Tests\Support\GitBinary;
use SugarCraft\GitServer\User;

/**
 * @covers \SugarCraft\GitServer\HttpSmartProtocol\Server
 */
final class ServerTest extends TestCase
{
    private Server $server;
    private Config $config;
    private string $tmpDir;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tmpDir = \sys_get_temp_dir() . '/http-smart-test-' . \uniqid();
        \mkdir($this->tmpDir, 0755, true);

        // Config points at THIS test's data directory: the S08 auth
        // budget ledger (P4-6b section 4: the per-bucket auth-ledger/
        // tree) is per-test state under
        // tmpDir, never a file shared through the /tmp/candy-git-server
        // default across suite runs and reruns.
        \file_put_contents($this->tmpDir . '/config.yaml', "name: http-smart-test\n");
        $this->config = Config::load($this->tmpDir . '/config.yaml');

        $this->server = new Server($this->config);

        // Create a test repo (PATH-resolved seed — finding 115: the bare
        // exec's failure was silent, so this class must hold the same
        // honest skip as the suites that spawn git children).
        GitBinary::require();
        $repoPath = $this->tmpDir . '/testrepo.git';
        \mkdir($repoPath, 0755, true);
        \exec('git init --bare ' . \escapeshellarg($repoPath) . ' 2>/dev/null');

        $repo = Repo::new('testrepo.git', $repoPath)->withPublic(true);
        $this->server->registerRepo($repo);

        // These arms model the published world: the anonymous-read lever is
        // raised (config opt-in). The lever-off default is pinned by
        // testAnonymousReadIsFailClosedByDefault below.
        $this->server->setAllowAnonymousRead(true);
    }

    protected function tearDown(): void
    {
        $this->server->setAllowAnonymousRead(false);
        $this->removeDirectory($this->tmpDir);
        parent::tearDown();
    }

    public function testAnonymousReadIsFailClosedByDefault(): void
    {
        $this->server->setAllowAnonymousRead(false);

        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame(401, $result['status']);
        $this->assertSame('Basic realm="candy-git-server"', $result['headers']['WWW-Authenticate']);
        $this->assertStringNotContainsString('refs/', $result['body']);
    }

    private function removeDirectory(string $dir): void
    {
        if (!\is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \RecursiveDirectoryIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($items as $item) {
            if ($item->isDir()) {
                @\rmdir($item->getPathname());
            } else {
                @\unlink($item->getPathname());
            }
        }
        @\rmdir($dir);
    }

    // -------------------------------------------------------------------------
    // handleRequest tests
    // -------------------------------------------------------------------------

    public function testHandleRequestReturnsOkStatusForValidRequest(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame(200, $result['status']);
    }

    public function testHandleRequestReturnsCorrectHeaders(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertArrayHasKey('headers', $result);
        $this->assertArrayHasKey('Date', $result['headers']);
        $this->assertArrayHasKey('Server', $result['headers']);
        $this->assertArrayHasKey('Connection', $result['headers']);
    }

    public function testHandleRequestReturnsErrorForMissingService(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            '',
            [],
            ''
        );

        $this->assertSame(400, $result['status']);
    }

    public function testHandleRequestReturnsErrorForInvalidService(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-foo',
            [],
            ''
        );

        $this->assertSame(400, $result['status']);
    }

    public function testHandleRequestReturnsErrorForNonexistentRepo(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/nonexistent.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame(404, $result['status']);
    }

    // -------------------------------------------------------------------------
    // Content-Type tests
    // -------------------------------------------------------------------------

    // Changed 2026-10-24 (the smart-HTTP transport round): the header value
    // was '...-advisory' — a typo git's client rejects. Spec value is
    // '...-advertisement' (verified against git 2.43 http-backend traffic).
    public function testHandleRequestSetsCorrectContentTypeForUploadPack(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame('application/x-git-upload-pack-advertisement', $result['headers']['Content-Type']);
    }

    public function testReceivePackAdvertisementRefusesAnonymousBeforeAnyBytes(): void
    {
        // Changed 2026-11-03 (review C-13/M-17): the push advertisement now
        // challenges anonymous callers with 401 + WWW-Authenticate instead
        // of answering 403 — one uniform "who are you?" answer means an
        // anonymous probe cannot map push policy (or repo existence rules)
        // through the status difference. No advertisement byte is emitted
        // either way; this pin keeps it that way.
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-receive-pack',
            [],
            ''
        );

        $this->assertSame(401, $result['status']);
        $this->assertSame('Basic realm="candy-git-server"', $result['headers']['WWW-Authenticate']);
        $this->assertStringNotContainsString('refs/', $result['body']);
    }

    public function testReceivePackAdvertisementServesAnAdminOverBasicAuth(): void
    {
        $this->server->registerUser(User::new('pusher')->withAdmin(true)
            ->withPasswordHash(\password_hash('pushpass', \PASSWORD_DEFAULT)));

        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-receive-pack',
            ['Authorization' => 'Basic ' . \base64_encode('pusher:pushpass')],
            ''
        );

        $this->assertSame(200, $result['status']);
        $this->assertSame('application/x-git-receive-pack-advertisement', $result['headers']['Content-Type']);
        // testrepo.git is EMPTY here — git answers with the capabilities^{}
        // fake-head packet (ground truth vs git receive-pack --advertise-refs).
        $this->assertStringContainsString('capabilities^{}', $result['body']);
        $this->assertStringContainsString('report-status', $result['body']);
    }

    // -------------------------------------------------------------------------
    // Route tests
    // -------------------------------------------------------------------------

    public function testHandleRequestRoutesToGitUploadPack(): void
    {
        $result = $this->server->handleRequest(
            'POST',
            '/testrepo.git/git-upload-pack',
            '',
            [],
            "want 1234567890123456789012345678901234567890\n\n"
        );

        // Exact status (finding 114): the path routed to the upload-pack
        // child and the raised lever let it through; the body is malformed
        // for the wire so the child dies (exit 128, 'bad line length')
        // and the response comes back empty at 200. A 403/404 here would
        // mean routing or the lever broke — both are now visible.
        $this->assertArrayHasKey('status', $result);
        $this->assertSame(200, $result['status']);
    }

    public function testHandleRequestRoutesToGitReceivePack(): void
    {
        // Changed 2026-11-03 (push wired): POST git-receive-pack is no
        // longer a stub — an anonymous client meets the auth challenge at
        // the gate, before the body is examined at all.
        $result = $this->server->handleRequest(
            'POST',
            '/testrepo.git/git-receive-pack',
            '',
            [],
            ''
        );

        // Push is wired: an anonymous POST meets the auth challenge before
        // anything else happens (the old honest 501 stub retired).
        $this->assertSame(401, $result['status']);
        $this->assertSame('Basic realm="candy-git-server"', $result['headers']['WWW-Authenticate'] ?? null);
        $this->assertStringContainsString('Authentication required', $result['body']);
    }

    public function testHandleRequestReturns404ForUnknownAction(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/unknown/action',
            '',
            [],
            ''
        );

        $this->assertSame(404, $result['status']);
    }

    public function testHandleRequestReturns404ForRootPath(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/',
            '',
            [],
            ''
        );

        $this->assertSame(404, $result['status']);
    }

    // -------------------------------------------------------------------------
    // Registration tests
    // -------------------------------------------------------------------------

    public function testRegisterRepoMakesRepoAccessible(): void
    {
        // Repo already registered in setUp
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        // Exact status (finding 114): a registered PUBLIC repo with the
        // lever raised answers the advertisement — 'not 404' would also
        // pass if the lever regressed to a 401 challenge.
        $this->assertSame(200, $result['status']);
    }

    public function testRegisterUserStoresUser(): void
    {
        $user = User::new('testuser');
        $this->server->registerUser($user);

        // The server should handle requests with this user
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        // Exact status (finding 114): the public repo answers anonymously
        // either way — registering the user does not change this response,
        // so pin the single truth rather than 'not a specific denial'.
        $this->assertSame(200, $result['status']);
    }

    // -------------------------------------------------------------------------
    // Response body tests
    // -------------------------------------------------------------------------

    public function testHandleRequestReturnsAdvertisementBody(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertNotEmpty($result['body']);
        // Packet line format: first 4 bytes are length prefix (binary representation of hex length)
        // Check that body has at least the flush packet (4 bytes of zeros)
        $this->assertGreaterThanOrEqual(4, \strlen($result['body']));
        // The last 4 bytes should be the flush packet "0000"
        $this->assertSame("\x30\x30\x30\x30", \substr($result['body'], -4));
    }

    // Changed 2026-10-24 (the smart-HTTP transport round): the old arm pinned
    // 'Transfer-Encoding: chunked' on a fully-buffered body — the header was
    // a lie (no chunked framing follows it). Honest shape: Content-Length.
    public function testBufferedResponsesCarryContentLengthNotChunked(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame((string) \strlen($result['body']), $result['headers']['Content-Length']);
        $this->assertArrayNotHasKey('Transfer-Encoding', $result['headers']);
    }

    // -------------------------------------------------------------------------
    // Error handling tests
    // -------------------------------------------------------------------------

    public function testHandleRequestOnAnUnregisteredRepoAnswers404(): void
    {
        // Honest name (069): this arm exercises the ROUTING miss, never an
        // exception. The 500 fallbacks it used to claim are pinned by the
        // two tests below.
        $server = new Server($this->config);

        // Without any registered repos, it should return 404
        $result = $server->handleRequest(
            'GET',
            '/nonexistent.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame(404, $result['status']);
    }

    public function testAFaultInsideRoutingFallsBackToTheServer500(): void
    {
        // (069) The generic catch in handleRequest turns any throw from
        // route() into a 500 'Internal server error' plus an operator log
        // line — until now that whole branch ran uncovered: deleting the
        // catch would have kept the suite green. Injection is a real fault
        // at a real seam: the LFS storage jail sits where the backend
        // wants a directory, so publishing an uploaded object throws
        // RuntimeException from LocalStorageBackend — and the boundary
        // must answer 500 with the fixed body, never leak the throw.
        $poison = $this->tmpDir . '/lfs';
        \file_put_contents($poison, 'not-a-directory');

        $server = new Server($this->config);
        $server->registerRepo(Repo::new('fault.git', $this->tmpDir . '/faultrepo.git'));
        $server->registerUser(User::new('boss')->withAdmin(true)->withPasswordHash(\password_hash('pw', \PASSWORD_DEFAULT)));

        try {
            $payload = 'hello-lfs';
            $oid = \hash('sha256', $payload);
            $result = $server->handleRequest(
                'PUT',
                "/fault.git/info/lfs/objects/{$oid}",
                '',
                ['Authorization' => 'Basic ' . \base64_encode('boss:pw')],
                $payload
            );

            $this->assertSame(500, $result['status'], 'a throw from route() answers the fixed 500, not a frame dump');
            $this->assertSame('Internal server error', $result['body']);
        } finally {
            @\unlink($poison);
        }
    }

    public function testAReceivePackChildThatNeverAnswersIsA500(): void
    {
        // (069) The second 500 door: handleReceivePack reports a child
        // that died without producing ANY in-band answer as
        // 500 'Receive-pack failed' (an empty report-status is a lie).
        // Drive it with a registered repo whose path is a plain directory
        // — the real git receive-pack dies on it, stderr tail goes to the
        // operator log, the client gets the bare failure status.
        if (!\exec('git --version 2>/dev/null')) {
            $this->markTestSkipped('the arm drives the real receive-pack child');
        }

        $bogus = $this->tmpDir . '/bogus.git';
        \mkdir($bogus, 0755, true);

        $server = new Server($this->config);
        $server->registerRepo(Repo::new('bogus.git', $bogus));
        $server->registerUser(User::new('boss')->withAdmin(true)->withPasswordHash(\password_hash('pw', \PASSWORD_DEFAULT)));

        $result = $server->handleRequest(
            'POST',
            '/bogus.git/git-receive-pack',
            '',
            ['Authorization' => 'Basic ' . \base64_encode('boss:pw')],
            '0000'
        );

        $this->assertSame(500, $result['status']);
        $this->assertSame('Receive-pack failed', $result['body'], 'the empty-answer contract names its own failure, not a generic fault');
    }

    public function testHandleRequestResponseHasAllRequiredFields(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertArrayHasKey('status', $result);
        $this->assertArrayHasKey('headers', $result);
        $this->assertArrayHasKey('body', $result);
    }

    // -------------------------------------------------------------------------
    // Auth header tests
    // -------------------------------------------------------------------------

    public function testHandleRequestAcceptsBasicAuth(): void
    {
        $user = User::new('testuser')->withPasswordHash(\password_hash('secret123', \PASSWORD_DEFAULT));
        $this->server->registerUser($user);

        $credentials = \base64_encode('testuser:secret123');
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            ['Authorization' => 'Basic ' . $credentials],
            ''
        );

        // Valid credentials authenticate; the public repo then answers —
        // exact pin (finding 114), where 'not 403' passed even on a 401.
        $this->assertSame(200, $result['status']);
    }

    public function testBasicAuthRejectsWrongPassword(): void
    {
        $user = User::new('authtest')->withPasswordHash(\password_hash('correct-password', \PASSWORD_DEFAULT));
        $this->server->registerUser($user);

        $credentials = \base64_encode('authtest:wrong-password');
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            ['Authorization' => 'Basic ' . $credentials],
            ''
        );

        // User should not be authenticated due to wrong password.
        // Since the repo is public, the request still succeeds on the
        // anonymous path — the auth rejection only bites private repos
        // (pinned by testAnonymousReadIsFailClosedByDefault / lever
        // tests). Exact pin per finding 114; the bcrypt-is-always-paid
        // oracle for this refusal lives in
        // testBasicAuthRefusalsAllPayABcryptVerify below.
        $this->assertSame(200, $result['status']);
    }

    public function testHandleRequestAcceptsCandyGitServerUserHeader(): void
    {
        $user = User::new('headeruser');
        $this->server->registerUser($user);

        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            ['X-CandyGitServer-User' => 'headeruser'],
            ''
        );

        // trust mode is off by default, so the header is ignored and the
        // public repo answers anonymously — exact pin (finding 114); the
        // proxy-trust arm that honors this header is pinned by the
        // user_trust_mode tests.
        $this->assertSame(200, $result['status']);
    }

    // -------------------------------------------------------------------------
    // Basic-auth timing alignment (user-enumeration oracle)
    // -------------------------------------------------------------------------

    public function testBasicAuthRefusalsAllPayABcryptVerify(): void
    {
        // Structural pin: the unknown-user and key-only refusals each verify
        // against the decoy digest before answering, so no refusal path can
        // skip bcrypt. The old shape — a bare `if ($user === null) return
        // null;` ahead of any verify — is the mutation this catches; the
        // uniform-401 behaviour alone cannot see it.
        $source = (string) \file_get_contents(__DIR__ . '/../../src/HttpSmartProtocol/Server.php');
        $start = \strpos($source, 'private function getUserFromHeaders');
        $end = \strpos($source, '// Custom CandyGitServer user header');
        self::assertNotFalse($start);
        self::assertNotFalse($end);
        $auth = \substr($source, (int) $start, (int) $end - (int) $start);

        self::assertStringNotContainsString('if ($user === null) return null;', $auth);
        self::assertSame(
            2,
            \substr_count($auth, 'self::basicAuthDecoyHash()'),
            'unknown-user and key-only refusals must each burn the decoy',
        );
        // S09 re-shaped the real-digest leg into the memoed verify; the
        // pin follows the intent, not the literal: the stored-hash check
        // must still gate the identity on its result.
        self::assertStringContainsString('if (!self::verifyCache()->verify($password, $hash, $username)) {', $auth);
    }

    public function testDecoyDigestIsCostMatchedAndNeverMatches(): void
    {
        $decoy = (string) (new \ReflectionMethod(Server::class, 'basicAuthDecoyHash'))->invoke(null);

        // Memoized: the mint is paid once per process and every refusal
        // burns the very same digest.
        self::assertSame(
            $decoy,
            (string) (new \ReflectionMethod(Server::class, 'basicAuthDecoyHash'))->invoke(null),
        );

        $info = \password_get_info($decoy);
        self::assertSame('bcrypt', $info['algoName']);
        // The bin mints credentials with PASSWORD_DEFAULT; the decoy must
        // burn the same work or the alignment is only approximate.
        $mintCost = \password_get_info(\password_hash('alignment-probe', \PASSWORD_DEFAULT))['options']['cost'] ?? null;
        self::assertSame($mintCost, $info['options']['cost'] ?? null);
        foreach (['', 'a', 'password', 'secret123', '$2y$10$00'] as $probe) {
            self::assertFalse(\password_verify($probe, $decoy));
        }
    }

    public function testUnknownKnownWrongAndKeyOnlyBasicAuthAnswerIdentically(): void
    {
        // Lever-down: authentication decides the answer, not the lever.
        $this->server->setAllowAnonymousRead(false);
        $this->server->registerUser(User::new('authtest')
            ->withPasswordHash(\password_hash('correct-password', \PASSWORD_DEFAULT)));
        $this->server->registerUser(User::new('keyonly'));

        $answers = [];
        foreach (['ghost:whatever', 'authtest:wrong-password', 'keyonly:whatever'] as $credential) {
            $answers[$credential] = $this->withoutVolatileDate($this->basicAuthInfoRefs($credential));
        }
        self::assertSame($answers['ghost:whatever'], $answers['authtest:wrong-password']);
        self::assertSame($answers['ghost:whatever'], $answers['keyonly:whatever']);
        self::assertSame(401, $answers['ghost:whatever']['status']);

        // The real credential still wins — the decoy equalizes refusals, it
        // does not disable authentication.
        $ok = $this->basicAuthInfoRefs('authtest:correct-password');
        self::assertSame(200, $ok['status']);
    }

    /** @return array{status: int, headers: array<string, string>, body: string} */
    private function basicAuthInfoRefs(string $credential): array
    {
        return $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            ['Authorization' => 'Basic ' . \base64_encode($credential)],
            '',
        );
    }

    /**
     * Strip the one volatile byte from an otherwise static refusal: the
     * second-granularity 'Date' header every request stamps from gmdate()
     * (src/HttpSmartProtocol/Server.php:178). Under CPU load the three
     * refused legs straddle a second boundary and the triad equality ends up
     * comparing wall-clock noise. Nothing else is dropped — status, every
     * other header and the body stay in the compared payload, so a genuine
     * refusal divergence (the user-enumeration oracle this guards) still
     * reddens the test.
     *
     * @param array{status: int, headers: array<string, string>, body: string} $answer
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function withoutVolatileDate(array $answer): array
    {
        unset($answer['headers']['Date']);

        return $answer;
    }

    // -------------------------------------------------------------------------
    // Case sensitivity tests
    // -------------------------------------------------------------------------

    public function testHandleRequestPathsAreCaseSensitive(): void
    {
        // Path with different case
        $result = $this->server->handleRequest(
            'GET',
            '/TESTREPO.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame(404, $result['status']);
    }

    // -------------------------------------------------------------------------
    // Response headers cache control tests
    // -------------------------------------------------------------------------

    public function testHandleRequestSetsNoCacheForRefsEndpoint(): void
    {
        $result = $this->server->handleRequest(
            'GET',
            '/testrepo.git/info/refs',
            'service=git-upload-pack',
            [],
            ''
        );

        $this->assertSame('no-cache', $result['headers']['Cache-Control']);
    }
}
