<?php

declare(strict_types=1);

namespace SugarCraft\Releases\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Promise\FulfilledPromise;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;
use SugarCraft\Releases\GitLabReleaseProvider;
use SugarCraft\Releases\ReleaseSelector;
use SugarCraft\Releases\ReleaseSource;

/**
 * The GitLab dialect of the feed family (BO-27): project-scoped list URLs,
 * link-collection artifacts wearing GitHub names, header authentication, and
 * the walk laws the shared base enforces — all hermetic behind a fake
 * handler, no socket ever opened.
 */
final class GitLabReleaseProviderTest extends TestCase
{
    private const API = 'https://gitlab.example.test';

    private string $dir = '';

    /** @var list<string> */
    private array $seen = [];

    /** @var list<array<string, string>> */
    private array $headersSeen = [];

    protected function setUp(): void
    {
        $this->dir = \sys_get_temp_dir() . '/bo27-gitlab-' . \bin2hex(\random_bytes(4));
        \mkdir($this->dir, 0777, true);
        $this->seen = [];
        $this->headersSeen = [];
    }

    protected function tearDown(): void
    {
        foreach (\glob($this->dir . '/*') ?: [] as $file) {
            \is_dir($file) ? @\rmdir($file) : @\unlink($file);
        }
        @\rmdir($this->dir);
    }

    public function testTheFeedUrlEncodesTheProjectAndAsksGitLabsOwnPageSize(): void
    {
        $client = $this->transport([
            '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100' => [200, '[]', ''],
        ]);

        [$refusal] = $this->provider($client)->listReleases();

        self::assertNull($refusal);
        self::assertSame([self::API . '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100'], $this->seen,
            'the repo slash rides percent-encoding, not a nested path');
    }

    public function testTheWalkAccumulatesSameAuthorityPagesAndDropsGitLabAutoLinks(): void
    {
        $pageOne = [
            ['tag_name' => 'candy-x/v1.0.0', 'name' => 'First', 'assets' => ['links' => [
                ['name' => 'candy-x.phar', 'url' => self::API . '/files/candy-x-v1.phar', 'external' => false],
                ['name' => 'sources', 'url' => self::API . '/archive.zip', 'external' => false],
            ]]],
        ];
        $pageTwo = [
            ['tag_name' => 'candy-x/v2.0.0', 'assets' => ['links' => [
                ['name' => 'candy-x.phar', 'url' => self::API . '/files/candy-x-v2.phar', 'external' => false],
                ['name' => 'candy-x.phar.sha256', 'url' => self::API . '/files/candy-x-v2.phar.sha256', 'external' => true],
                ['name' => 'commit', 'url' => self::API . '/commit.patch', 'external' => false],
            ]]],
        ];
        $client = $this->transport([
            '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100' => [200, (string) \json_encode($pageOne), '<' . self::API . '/api/v4/projects/detain%2Fbo27-repo/releases?page=2&per_page=100>; rel="next"'],
            '/api/v4/projects/detain%2Fbo27-repo/releases?page=2&per_page=100' => [200, (string) \json_encode($pageTwo), ''],
        ]);

        [$refusal, $releases] = $this->provider($client)->listReleases();

        self::assertNull($refusal);
        self::assertCount(2, $this->seen);
        self::assertSame(['candy-x/v1.0.0', 'candy-x/v2.0.0'], \array_column($releases, 'tag_name'));
        self::assertSame([
            ['name' => 'candy-x.phar', 'browser_download_url' => self::API . '/files/candy-x-v1.phar'],
        ], $releases[0]['assets'], 'the sources auto-archive never poses as a published artifact');
        self::assertSame([
            ['name' => 'candy-x.phar', 'browser_download_url' => self::API . '/files/candy-x-v2.phar'],
            ['name' => 'candy-x.phar.sha256', 'browser_download_url' => self::API . '/files/candy-x-v2.phar.sha256'],
        ], $releases[1]['assets'], 'external links are legitimate mirrors and stay mapped');
        // The whole point of the reshaping: the shipped selector reads the feed
        // without knowing it was ever not GitHub.
        $picked = ReleaseSelector::for($this->source())->selectRelease($releases);
        self::assertNotNull($picked);
        self::assertSame('v2.0.0', $picked['version']);
        self::assertSame(self::API . '/files/candy-x-v2.phar', $picked['pharUrl']);
        self::assertSame(self::API . '/files/candy-x-v2.phar.sha256', $picked['sidecarUrl']);
    }

    public function testThePrivateTokenRidesEveryRequestHeaderAndNowhereElse(): void
    {
        $client = $this->transport([
            '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100' => [200, '[]', ''],
            '/files/candy-x.phar' => [404, 'gone', ''],
        ]);

        [$refusal] = $this->provider($client)->withPrivateToken('sekrit-gitlab-token')->listReleases();
        self::assertNull($refusal);
        [$assetRefusal] = $this->provider($client)->withPrivateToken('sekrit-gitlab-token')->fetchAsset(self::API . '/files/candy-x.phar', 'candy-x.phar');
        self::assertStringContainsString('HTTP 404', (string) $assetRefusal);

        foreach ($this->headersSeen as $headers) {
            self::assertSame('sekrit-gitlab-token', $headers['PRIVATE-TOKEN'] ?? null, 'the token is per-request wire material');
            self::assertSame('application/json', $headers['Accept'], 'the dialect Accept reaches the wire over client defaults');
            self::assertSame('candy-x-self-update', $headers['User-Agent']);
        }
        self::assertCount(2, $this->headersSeen);
        // The request array stays a header layer: client-level config (the
        // curl ceilings, the default token) never rides inside per-request
        // options, so Guzzle merges the client defaults with them.
        self::assertArrayNotHasKey('connect_timeout', $this->headersSeen[0], 'the header set names nothing but headers');
        self::assertStringNotContainsString('sekrit-gitlab-token', (string) $assetRefusal,
            'a refusal quotes the status, never the credential');
    }

    public function testAKeylessFeedSendsNoTokenHeaderAtAll(): void
    {
        $client = $this->transport([
            '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100' => [200, '[]', ''],
        ]);

        $this->provider($client)->listReleases();

        // The request-layer headers stay minimal (the ceilings and the
        // client-carried defaults live in transportOptions(), not here);
        // the credential header simply is not in the set.
        $headers = $this->headersSeen[0];
        self::assertSame('application/json', $headers['Accept']);
        self::assertArrayNotHasKey('PRIVATE-TOKEN', $headers);
    }

    public function testTheSinkLegPhrasesThroughTheRendererSeamToo(): void
    {
        $client = $this->transport([
            '/files/candy-x.phar' => [404, 'gone', ''],
        ]);
        $sink = $this->dir . '/phar.bin';
        \file_put_contents($sink, 'STALE');

        $provider = $this->provider($client)->withRenderer(
            static fn (string $key, array $params): string => 'rendered:' . $key . ':' . $params['reason'],
        );
        [$refusal] = $provider->fetchAsset(self::API . '/files/candy-x.phar', 'candy-x.phar', $sink);

        self::assertSame('rendered:selfupdate.download_failed:HTTP 404', $refusal, 'sink legs phrase download refusals through the same renderer');
        self::assertFileDoesNotExist($sink);
    }

    public function testAGitLabStatusRefusalAndSinkDeleteMatchTheGitHubLaws(): void
    {
        $client = $this->transport([
            '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100' => [500, 'backend exploded', ''],
            '/files/candy-x.phar' => [503, 'half-truth', ''],
        ]);
        $sink = $this->dir . '/doomed.phar';
        \file_put_contents($sink, 'STALE');

        [$refusal, $releases] = $this->provider($client)->listReleases();
        self::assertIsString($refusal);
        self::assertStringContainsString('HTTP 500', $refusal);
        self::assertSame([], $releases);

        [$assetRefusal] = $this->provider($client)->fetchAsset(self::API . '/files/candy-x.phar', 'candy-x.phar', $sink);
        self::assertStringContainsString('HTTP 503', (string) $assetRefusal);
        self::assertFileDoesNotExist($sink, 'a sink the feed failed over must not survive to the caller error path');
    }

    public function testAHopOffTheFeedAuthorityEndsTheWalkInsteadOfLeakingTheToken(): void
    {
        $client = $this->transport([
            '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100' => [200, '[{"tag_name":"candy-x/v1.0.0"}]', '<' . 'https://attorney.invalid/next' . '>; rel="next"'],
        ]);

        [$refusal, $releases] = $this->provider($client)->withPrivateToken('sekrit-gitlab-token')->listReleases();

        self::assertNull($refusal);
        self::assertCount(1, $this->seen, 'the walk stays on the feed authority; a header cannot dial a foreign host');
        self::assertCount(1, $releases);
    }

    public function testTheRetryBudgetReissuesTransientStatusesThroughTheSharedBase(): void
    {
        $attempts = 0;
        $slept = [];
        $handler = function (RequestInterface $request, array $options) use (&$attempts, &$slept): mixed {
            $attempts++;
            $this->seen[] = (string) $request->getUri();
            $this->headersSeen[] = \array_map(static fn (array $v): string => $v[0], $request->getHeaders());

            return new FulfilledPromise(new Response(429, [], Utils::streamFor('quota')));
        };
        $client = new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
        $policy = \SugarCraft\Releases\RetryPolicy::new()
            ->withAttempts(3)
            ->withBaseDelaySeconds(1.0)
            ->withSleeper(static function (float $seconds) use (&$slept): void {
                $slept[] = $seconds;
            });

        // The budget's law under a feed that never recovers: every transient
        // answer re-issues until the attempts run out (two sleeps, three
        // dials), and depletion phrases a refusal naming the last status —
        // the retry loop cannot silently convert a stalled feed into an
        // empty catalog.
        $provider = $this->provider($client)->withRetryPolicy($policy)->withRenderer(
            static fn (string $key, array $params): string => 'rendered:' . $key,
        );
        [$refusal, $releases] = $provider->listReleases();

        self::assertSame('rendered:selfupdate.fetch_failed', $refusal);
        self::assertSame([], $releases);
        self::assertSame(3, $attempts);
        self::assertSame([1.0, 2.0], $slept, 'the exponential curve spends between attempts, not after the last');
    }

    public function testTheApiBaseGrammarRefusesEverythingThatIsNotAnHttpsEndpoint(): void
    {
        $provider = GitLabReleaseProvider::new($this->source())->withApiBase(self::API);

        foreach ([
            'http://cleartext.example.test',
            'https://host.test/?page=2',
            'https://user:pw@host.test',
            'https://host.test/#frag',
            'git@example.test:group/proj.git',
        ] as $rejected) {
            try {
                $provider->withApiBase($rejected);
                self::fail('the base grammar accepted: ' . $rejected);
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('https URL without credentials', $e->getMessage());
            }
        }

        // Accepted shapes: the SaaS default, a port, and a mounted path.
        self::assertSame(GitLabReleaseProvider::DEFAULT_API_BASE . '/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100',
            (string) (new \ReflectionMethod(GitLabReleaseProvider::class, 'feedStartUrl'))->invoke(GitLabReleaseProvider::new($this->source())->withApiBase('')));
    }

    public function testMountedSelfManagedPathsSurviveWhileTheQueryAndFragmentDoNot(): void
    {
        $feed = (new \ReflectionMethod(GitLabReleaseProvider::class, 'feedStartUrl'))
            ->invoke(GitLabReleaseProvider::new($this->source())->withApiBase(self::API . '/gitlab/'));

        self::assertSame(self::API . '/gitlab/api/v4/projects/detain%2Fbo27-repo/releases?per_page=100', $feed);
    }

    public function testTokenControlBytesAreRefusedWithoutEchoingTheValue(): void
    {
        try {
            GitLabReleaseProvider::new($this->source())->withPrivateToken("line1\nline2");
            self::fail('a token carrying newlines would corrupt the header framing');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString('line1', $e->getMessage());
        }
    }

    public function testTheStaticOptionsCarryTheSharedCeilingsAndPlainJsonAcceptance(): void
    {
        $options = GitLabReleaseProvider::gitlabOptions($this->source());

        self::assertFalse($options['http_errors']);
        self::assertTrue($options['verify'], 'TLS peer verification stays spelled out on every feed');
        self::assertSame(5.0, $options['connect_timeout']);
        self::assertSame(60.0, $options['read_timeout']);
        self::assertSame('application/json', $options['headers']['Accept']);
        self::assertStringNotContainsString('vnd.github', \json_encode($options) ?: '');
    }

    /** @param array<string, array{0:int,1:string,2:string}> $routes */
    private function transport(array $routes): Client
    {
        $seen = &$this->seen;
        $snapshots = &$this->headersSeen;
        $handler = static function (RequestInterface $request, array $options) use ($routes, &$seen, &$snapshots): mixed {
            $uri = (string) $request->getUri();
            $seen[] = $uri;
            $snapshots[] = \array_map(static fn (array $v): string => $v[0], $request->getHeaders());
            $path = (string) \parse_url($uri, \PHP_URL_PATH);
            $query = (string) \parse_url($uri, \PHP_URL_QUERY);
            $route = $routes[$path . ($query === '' ? '' : '?' . $query)] ?? $routes[$path] ?? null;
            self::assertNotNull($route, 'unrouted URI: ' . $uri);
            [$status, $body, $link] = $route;
            $headers = $link === '' ? [] : ['Link' => $link];
            if (($options['sink'] ?? null) !== null) {
                if ($status < 400) {
                    \file_put_contents($options['sink'], $body);
                }

                return new FulfilledPromise(new Response($status, $headers));
            }

            return new FulfilledPromise(new Response($status, $headers, Utils::streamFor($body)));
        };

        return new Client(['handler' => HandlerStack::create($handler), 'http_errors' => false]);
    }

    private function provider(Client $client): GitLabReleaseProvider
    {
        return GitLabReleaseProvider::new($this->source())->withApiBase(self::API)->withHttp($client);
    }

    private function source(): ReleaseSource
    {
        return ReleaseSource::new('detain/bo27-repo', 'candy-x');
    }
}
